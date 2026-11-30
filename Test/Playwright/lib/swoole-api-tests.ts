import {
    test,
    expect,
    configure,
    requireSwooleServer,
    openHomepageWithSwoole,
    graphql,
    nativeGraphql,
    createCustomer,
    createCustomerToken,
    getSigninTokenFromBrowserStorage,
    customerA,
    customerB,
} from './swoole-api';

const STORE_CONFIG_QUERY = '{ storeConfig { store_code base_url } }';
const CUSTOMER_QUERY = '{ customer { email } }';

/**
 * Shared test cases for Luma and Hyva, so both themes are covered with the very same assertions
 */
export function defineSwooleApiTests(theme: string) {
    test.beforeEach(async function ({page}) {
        await requireSwooleServer(page);
        await configure(page, theme);
        await openHomepageWithSwoole(page);
    });

    test('returns the same store configuration as the regular GraphQL endpoint', async function ({page}) {
        const swoole = await graphql(page, STORE_CONFIG_QUERY);
        expect(swoole.status, swoole.text).toBe(200);
        expect(swoole.json?.data?.storeConfig?.store_code, swoole.text).toBe('default');

        const native = await nativeGraphql(page, STORE_CONFIG_QUERY);
        expect(swoole.json?.data).toEqual(native.data);
    });

    test('supports GraphQL GET requests', async function ({page}) {
        const result = await graphql(page, STORE_CONFIG_QUERY, {method: 'GET'});
        expect(result.status, result.text).toBe(200);
        expect(result.json?.data?.storeConfig?.store_code, result.text).toBe('default');
    });

    test('rejects invalid JSON with a generic error', async function ({page}) {
        const result = await graphql(page, '', {body: '{"query":'});
        expect(result.status).toBe(400);
        expect(result.json?.errors?.[0]?.message, result.text).toBe('Invalid JSON request');
    });

    test('does not expose internals in GraphQL errors', async function ({page}) {
        const result = await graphql(page, '{ thisFieldDoesNotExist }');
        expect(result.json?.errors?.length, result.text).toBeGreaterThan(0);
        expect(result.text).not.toMatch(/\.php|#\d+ \/|Stack trace/);
    });

    test('does not leak the customer identity to following requests', async function ({page}) {
        await createCustomer(page, theme, customerA);
        const tokenA = await createCustomerToken(page, customerA);
        await createCustomer(page, theme, customerB);
        const tokenB = await createCustomerToken(page, customerB);

        for (let i = 0; i < 3; i++) {
            const first = await graphql(page, CUSTOMER_QUERY, {token: tokenA});
            expect(first.json?.data?.customer?.email, first.text).toBe(customerA.email);

            const guest = await graphql(page, CUSTOMER_QUERY);
            expect(guest.json?.data?.customer ?? null, guest.text).toBeNull();
            expect(guest.json?.errors?.length, guest.text).toBeGreaterThan(0);
            expect(guest.text).not.toContain(customerA.email);

            const second = await graphql(page, CUSTOMER_QUERY, {token: tokenB});
            expect(second.json?.data?.customer?.email, second.text).toBe(customerB.email);
        }
    });

    test('accepts the token of the logged-in customer from the browser storage', async function ({page}) {
        await configure(page, theme, {modules: ['Hyva_GraphqlTokens'], customer: {...customerA, login: true}});
        await openHomepageWithSwoole(page);

        const signinToken = await getSigninTokenFromBrowserStorage(page);
        const result = await graphql(page, CUSTOMER_QUERY, {token: signinToken});
        expect(result.json?.data?.customer?.email, result.text).toBe(customerA.email);
    });
}
