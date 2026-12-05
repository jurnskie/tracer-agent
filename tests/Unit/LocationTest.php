<?php

declare(strict_types=1);

namespace Tracer\Agent\Tests\Unit;

use Exception;
use Illuminate\View\ViewException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Tracer\Agent\Location;

final class LocationTest extends TestCase
{
    private Location $location;

    protected function setUp(): void
    {
        $this->location = new Location('/srv/releases/42', '/srv/releases/42/public', ownPath: '/srv/releases/42/vendor/jurnskie/tracer-agent/src');
    }

    #[Test]
    public function pathsInsideTheAppAreMadeRelativeToItsBasePath(): void
    {
        $this->assertSame('app/Http/Controllers/OrderController.php', $this->location->relative('/srv/releases/42/app/Http/Controllers/OrderController.php'));
        $this->assertSame('/usr/share/php/Foo.php', $this->location->relative('/usr/share/php/Foo.php'));
    }

    #[Test]
    public function theFirstApplicationFrameOfATraceIsItsLocation(): void
    {
        $trace = [
            ['file' => '/srv/releases/42/vendor/jurnskie/tracer-agent/src/Watchers/QueryWatcher.php', 'line' => 30],
            ['file' => '/srv/releases/42/vendor/laravel/framework/src/Illuminate/Database/Connection.php', 'line' => 800],
            ['function' => 'call_user_func'],
            ['file' => '/srv/releases/42/app/Models/Order.php', 'line' => 12],
            ['file' => '/srv/releases/42/routes/web.php', 'line' => 5],
        ];

        $this->assertSame('app/Models/Order.php:12', $this->location->inTrace($trace));
    }

    #[Test]
    public function aTraceWithoutApplicationFramesFallsBackToAPackageOutsideTheFramework(): void
    {
        $trace = [
            ['file' => '/srv/releases/42/vendor/laravel/framework/src/Illuminate/Database/Connection.php', 'line' => 800],
            ['file' => '/srv/releases/42/vendor/statamic/cms/src/Stache/Stores/Store.php', 'line' => 77],
            ['file' => '/srv/releases/42/vendor/statamic/cms/src/Http/Controllers/FrontendController.php', 'line' => 30],
            ['file' => '/srv/releases/42/public/index.php', 'line' => 17],
        ];

        $this->assertSame('vendor/statamic/cms/src/Stache/Stores/Store.php:77', $this->location->inTrace($trace));
        $this->assertNull($this->location->inTrace([['file' => '/srv/releases/42/artisan', 'line' => 13]]));
    }

    #[Test]
    public function anExceptionThrownInTheAppIsLocatedWhereItWasThrown(): void
    {
        $exception = $this->thrownAt(new RuntimeException('broke'), '/srv/releases/42/app/Actions/PlaceOrder.php', 40, []);

        $this->assertSame('app/Actions/PlaceOrder.php:40', $this->location->forException($exception));
    }

    #[Test]
    public function anExceptionThrownInVendorCodeIsLocatedAtTheAppCodeThatCalledIt(): void
    {
        $exception = $this->thrownAt(new RuntimeException('No query results'), '/srv/releases/42/vendor/laravel/framework/src/Illuminate/Database/Eloquent/Builder.php', 600, [
            ['file' => '/srv/releases/42/vendor/laravel/framework/src/Illuminate/Database/Eloquent/Model.php', 'line' => 2400],
            ['file' => '/srv/releases/42/app/Http/Controllers/OrderController.php', 'line' => 21],
        ]);

        $this->assertSame('app/Http/Controllers/OrderController.php:21', $this->location->forException($exception));
    }

    #[Test]
    public function anExceptionWithOnlyVendorFramesKeepsTheLineThatThrewIt(): void
    {
        $exception = $this->thrownAt(new RuntimeException('broke'), '/srv/releases/42/vendor/acme/sdk/src/Client.php', 9, [
            ['file' => '/srv/releases/42/public/index.php', 'line' => 17],
        ]);

        $this->assertSame('vendor/acme/sdk/src/Client.php:9', $this->location->forException($exception));
    }

    #[Test]
    public function aViewExceptionIsLocatedAtTheView(): void
    {
        $exception = new ViewException('Undefined variable $order (View: /srv/releases/42/resources/views/orders/show.blade.php)', 0, 1, '/srv/releases/42/storage/framework/views/abc.php', 3, new RuntimeException('Undefined variable $order'));

        $this->assertSame('resources/views/orders/show.blade.php', $this->location->forException($exception));
    }

    /** @param  list<array<string, mixed>>  $trace */
    private function thrownAt(Exception $exception, string $file, int $line, array $trace): Exception
    {
        (new ReflectionProperty(Exception::class, 'file'))->setValue($exception, $file);
        (new ReflectionProperty(Exception::class, 'line'))->setValue($exception, $line);
        (new ReflectionProperty(Exception::class, 'trace'))->setValue($exception, $trace);

        return $exception;
    }
}
