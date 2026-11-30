<?php

declare(strict_types=1);

namespace Yireo\SwooleApi\Test\Integration;

use Laminas\Http\Headers;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Customer\Test\Fixture\Customer as CustomerFixture;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Integration\Api\CustomerTokenServiceInterface;
use Magento\Store\Api\StoreRepositoryInterface;
use Magento\TestFramework\Fixture\AppArea;
use Magento\TestFramework\Fixture\AppIsolation;
use Magento\TestFramework\Fixture\DataFixture;
use Magento\TestFramework\Fixture\DataFixtureStorageManager;
use Magento\TestFramework\Fixture\DbIsolation;
use Magento\TestFramework\Helper\Bootstrap;
use Magento\Webapi\Model\Authorization\TokenUserContext;
use PHPUnit\Framework\TestCase;
use Yireo\SwooleApi\Http\StateResetter;

#[AppArea('graphql'), AppIsolation(true), DbIsolation(false)]
class StateResetterTest extends TestCase
{
    #[
        DataFixture(CustomerFixture::class, as: 'customerA'),
        DataFixture(CustomerFixture::class, as: 'customerB'),
    ]
    public function testCustomerIdentityDoesNotLeakToNextRequest(): void
    {
        $stateResetter = Bootstrap::getObjectManager()->get(StateResetter::class);
        $userContext = Bootstrap::getObjectManager()->get(TokenUserContext::class);
        $tokenA = $this->createToken('customerA');
        $tokenB = $this->createToken('customerB');

        $this->setAuthorization($tokenA);
        $this->assertSame($this->getCustomerId('customerA'), (int)$userContext->getUserId());
        $this->assertSame(UserContextInterface::USER_TYPE_CUSTOMER, $userContext->getUserType());
        $stateResetter->reset();

        $this->setAuthorization('');
        $this->assertNull($userContext->getUserId());
        $stateResetter->reset();

        $this->setAuthorization($tokenB);
        $this->assertSame($this->getCustomerId('customerB'), (int)$userContext->getUserId());
    }

    #[DataFixture(CustomerFixture::class, as: 'customerA')]
    public function testCustomerIdentityIsCachedWithoutReset(): void
    {
        $userContext = Bootstrap::getObjectManager()->get(TokenUserContext::class);

        $this->setAuthorization($this->createToken('customerA'));
        $this->assertSame($this->getCustomerId('customerA'), (int)$userContext->getUserId());

        $this->setAuthorization('');
        $this->assertSame($this->getCustomerId('customerA'), (int)$userContext->getUserId());
    }

    public function testSharedResponseIsReset(): void
    {
        $response = Bootstrap::getObjectManager()->get(HttpResponse::class);
        $response->setHeader('X-Swoole-Test', 'customer_1');
        $response->setHttpResponseCode(403);

        Bootstrap::getObjectManager()->get(StateResetter::class)->reset();

        $this->assertFalse($response->getHeader('X-Swoole-Test'));
        $this->assertSame(200, $response->getStatusCode());
    }

    public function testCachedStoresAreReloaded(): void
    {
        $storeRepository = Bootstrap::getObjectManager()->get(StoreRepositoryInterface::class);
        $store = $storeRepository->get('default');
        $this->assertSame($store, $storeRepository->get('default'));

        Bootstrap::getObjectManager()->get(StateResetter::class)->reset();

        $this->assertNotSame($store, $storeRepository->get('default'));
    }

    public function testStateResetterIsShared(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $this->assertSame($objectManager->get(StateResetter::class), $objectManager->get(StateResetter::class));
    }

    private function setAuthorization(string $token): void
    {
        $headers = new Headers();
        if ($token !== '') {
            $headers->addHeaderLine('Authorization', 'Bearer '.$token);
        }

        Bootstrap::getObjectManager()->get(RequestInterface::class)->setHeaders($headers);
    }

    private function createToken(string $fixtureName): string
    {
        $customer = DataFixtureStorageManager::getStorage()->get($fixtureName);

        return Bootstrap::getObjectManager()->get(CustomerTokenServiceInterface::class)
            ->createCustomerAccessToken($customer->getEmail(), 'password');
    }

    private function getCustomerId(string $fixtureName): int
    {
        return (int)DataFixtureStorageManager::getStorage()->get($fixtureName)->getId();
    }
}
