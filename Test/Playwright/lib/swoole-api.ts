import {test, expect, Page} from '@playwright/test';

export const HYVA_THEME = 'Hyva/default-csp';
export const LUMA_THEME = 'Magento/luma';

export const customerA = {email: 'yireo-swoole-a@example.com', password: 'Yireo-Swoole-Password123!'};
export const customerB = {email: 'yireo-swoole-b@example.com', password: 'Yireo-Swoole-Password123!'};

export type GraphQlResult = {data?: Record<string, any>; errors?: {message: string}[]};

type GraphQlOptions = {method?: 'GET' | 'POST'; token?: string; body?: string};

type Customer = {email: string; password: string};

const token = () => process.env.TEST_TOKEN;

export const swooleUrl = () => (process.env.SWOOLE_API_URL || 'http://php-fpm:4000').replace(/\/$/, '');

/**
 * Skip when no Swoole server is listening, because the server needs the Swoole PHP extension and is started manually
 */
export async function requireSwooleServer(page: Page) {
    let reachable = false;
    try {
        const response = await page.request.post(swooleUrl() + '/graphql', {
            headers: {'Content-Type': 'application/json'},
            data: {query: '{ storeConfig { store_code } }'},
            timeout: 5000,
        });
        reachable = response.status() < 500;
    } catch (error) {
        reachable = false;
    }

    test.skip(!reachable, `No Swoole API server at ${swooleUrl()} (start it with "php ./appserver.php")`);
}

export async function configure(page: Page, theme: string, payload: Record<string, any> = {}) {
    const response = await page.request.post('/loki_functional_tests/index/configure?token=' + token(), {
        form: {config: JSON.stringify({theme, config: {}, ...payload})},
    });

    const body = await response.text();
    let data: any;
    try {
        data = JSON.parse(body);
    } catch (error) {
        throw new Error(`Configure endpoint returned no JSON (status ${response.status()}): ${body.slice(0, 500)}`);
    }

    const missingModules = String(data.error ?? '').startsWith('Modules not active');
    test.skip(missingModules, String(data.error));
    if (data.error) {
        throw new Error('Configure error: ' + data.error);
    }

    const themeErrors: string[] = data.result?.theme?.errors ?? [];
    test.skip(themeErrors.some(error => error.includes('not found')), `Theme "${theme}" is not installed`);
    expect(themeErrors, 'Configure theme errors').toEqual([]);
}

/**
 * Open the storefront and send every GraphQL call of the page to the Swoole server instead of PHP-FPM
 */
export async function openHomepageWithSwoole(page: Page) {
    await page.route('**/graphql**', async route => {
        const url = new URL(route.request().url());
        const response = await route.fetch({url: swooleUrl() + url.pathname + url.search});
        await route.fulfill({response});
    });

    const response = await page.goto('/', {waitUntil: 'load'});
    expect(response, 'Homepage response').not.toBeNull();
    expect(response!.status()).toBe(200);
}

/**
 * Send a GraphQL request from within the page, like a storefront component would do
 */
export async function graphql(page: Page, query: string, options: GraphQlOptions = {}) {
    return page.evaluate(async ({query, method, token, body}) => {
        const headers: Record<string, string> = {'Content-Type': 'application/json', 'Store': 'default'};
        if (token) {
            headers['Authorization'] = 'Bearer ' + token;
        }

        const url = method === 'GET' ? '/graphql?query=' + encodeURIComponent(query) : '/graphql';
        const response = await fetch(url, {
            method,
            headers,
            credentials: 'omit',
            body: method === 'GET' ? undefined : (body || JSON.stringify({query})),
        });

        const text = await response.text();
        let json: any = null;
        try {
            json = JSON.parse(text);
        } catch (error) {
            json = null;
        }

        return {status: response.status, text, json: json as {data?: Record<string, any>; errors?: {message: string}[]} | null};
    }, {query, method: options.method ?? 'POST', token: options.token ?? '', body: options.body ?? ''});
}

export async function nativeGraphql(page: Page, query: string): Promise<GraphQlResult> {
    const response = await page.request.post('/graphql', {
        headers: {'Content-Type': 'application/json', 'Store': 'default'},
        data: {query},
    });

    return response.json();
}

export async function createCustomer(page: Page, theme: string, customer: Customer) {
    await configure(page, theme, {customer: {...customer}});
}

export async function createCustomerToken(page: Page, customer: Customer): Promise<string> {
    const result = await graphql(page, `mutation { generateCustomerToken(
        email: "${customer.email}", password: "${customer.password}"
    ) { token } }`);

    const customerToken = result.json?.data?.generateCustomerToken?.token;
    expect(customerToken, result.text).toBeTruthy();

    return customerToken;
}

/**
 * Read the token that Hyva_GraphqlTokens adds to the customer section data
 *
 * Hyva loads the section data on every page load, while Luma only reloads it when it is invalidated by a frontend
 * action. Because the customer is logged in via the configure endpoint, Luma is asked to reload the section here.
 */
export async function getSigninTokenFromBrowserStorage(page: Page): Promise<string> {
    await page.evaluate(() => new Promise<void>(resolve => {
        const requireJs = (window as any).require;
        if (typeof requireJs !== 'function') {
            resolve();
            return;
        }

        requireJs(['Magento_Customer/js/customer-data'], (customerData: any) => {
            customerData.reload(['customer'], true).always(() => resolve());
        }, () => resolve());
    }));

    let signinToken = '';
    await expect.poll(async () => {
        signinToken = await page.evaluate(() => {
            const storage = JSON.parse(window.localStorage.getItem('mage-cache-storage') || '{}');
            return storage.customer?.signin_token ?? '';
        });

        return signinToken;
    }, {message: 'signin_token in mage-cache-storage (is Hyva_GraphqlTokens enabled?)', timeout: 20000}).not.toBe('');

    return signinToken;
}

export {test, expect};
