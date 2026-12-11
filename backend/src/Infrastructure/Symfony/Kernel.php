<?php
declare(strict_types=1);

namespace Atelier\Infrastructure\Symfony;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

final class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public static function fromEnvironment(): self
    {
        $environment = getenv('APP_ENV') ?: 'prod';
        $debug = getenv('APP_DEBUG');
        date_default_timezone_set(getenv('APP_TIMEZONE') ?: 'Europe/Paris');

        return new self($environment, $debug === false ? $environment !== 'prod' : filter_var($debug, FILTER_VALIDATE_BOOL));
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import(__DIR__.'/Http/', 'attribute');
    }
}
