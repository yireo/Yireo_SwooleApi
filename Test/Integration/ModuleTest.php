<?php

declare(strict_types=1);

namespace Yireo\SwooleApi\Test\Integration;

use Magento\Framework\Module\ModuleListInterface;
use Magento\TestFramework\Fixture\AppArea;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;
use Yireo\SwooleApi\Http\AppServer;
use Yireo\SwooleApi\Http\RequestValidator;
use Yireo\SwooleApi\Http\StateResetter;

#[AppArea('graphql')]
class ModuleTest extends TestCase
{
    public function testModuleIsEnabled(): void
    {
        $moduleList = Bootstrap::getObjectManager()->get(ModuleListInterface::class);
        $this->assertTrue($moduleList->has('Yireo_SwooleApi'));
    }

    public function testServerClassesCanBeCreated(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $this->assertInstanceOf(StateResetter::class, $objectManager->get(StateResetter::class));
        $this->assertInstanceOf(RequestValidator::class, $objectManager->get(RequestValidator::class));
        $this->assertInstanceOf(AppServer::class, $objectManager->get(AppServer::class));
    }
}
