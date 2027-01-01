<?php

declare(strict_types=1);

namespace tests;

use Exception;
use flight\Engine;
use flight\template\View;
use PHPUnit\Framework\TestCase;

/**
 * Regression tests for GHSA-2ff3-x8x4-j9r6: when one Engine handles several requests
 * (tests, Swoole, Workerman, ...), view variables from one request must not show up in the next,
 * while variables set before the first start() stay available.
 */
class ViewVarsBetweenRequestsTest extends TestCase
{
    private string $viewsPath;

    protected function setUp(): void
    {
        $_SERVER = [];
        $_REQUEST = [];
        $this->viewsPath = sys_get_temp_dir() . '/flight_view_vars_' . uniqid();
        mkdir($this->viewsPath);
        file_put_contents(
            $this->viewsPath . '/show.php',
            'site=<?php echo $site ?? "NONE"; ?> token=<?php echo $token ?? "NONE"; ?> bf=<?php echo $bf ?? "NONE"; ?>'
        );
        file_put_contents($this->viewsPath . '/component.php', 'component:<?php echo $token ?? "NONE"; ?>');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->viewsPath . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->viewsPath);
        $_SERVER = [];
        $_REQUEST = [];
    }

    private function newEngine(): Engine
    {
        $engine = new Engine();
        $engine->set('flight.views.path', $this->viewsPath);
        return $engine;
    }

    private function request(Engine $engine, string $uri): string
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = $uri;
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        ob_start();
        $engine->start();
        return trim((string) ob_get_clean());
    }

    public function testViewVarsDoNotLeakIntoNextRequest(): void
    {
        $engine = $this->newEngine();
        $engine->route('GET /first', function () use ($engine) {
            $engine->render('show', ['token' => 'req1']);
        });
        $engine->route('GET /second', function () use ($engine) {
            $engine->render('show');
        });

        $this->assertSame('site=NONE token=req1 bf=NONE', $this->request($engine, '/first'));
        $this->assertSame('site=NONE token=NONE bf=NONE', $this->request($engine, '/second'));
    }

    public function testViewSetDuringRequestDoesNotLeak(): void
    {
        $engine = $this->newEngine();
        $engine->route('GET /first', function () use ($engine) {
            $engine->view()->set('token', 'secret');
            $engine->render('show');
        });
        $engine->route('GET /second', function () use ($engine) {
            $engine->render('show');
        });

        $this->assertSame('site=NONE token=secret bf=NONE', $this->request($engine, '/first'));
        $this->assertSame('site=NONE token=NONE bf=NONE', $this->request($engine, '/second'));
        $this->assertSame('site=NONE token=NONE bf=NONE', $this->request($engine, '/second'));
    }

    public function testVarsSetBeforeFirstStartAreKept(): void
    {
        $engine = $this->newEngine();
        $engine->view()->set('site', 'Flight');
        $engine->route('GET /first', function () use ($engine) {
            $engine->render('show', ['token' => 'req1']);
        });
        $engine->route('GET /second', function () use ($engine) {
            $engine->render('show');
        });

        $this->assertSame('site=Flight token=req1 bf=NONE', $this->request($engine, '/first'));
        $this->assertSame('site=Flight token=NONE bf=NONE', $this->request($engine, '/second'));
        $this->assertSame('site=Flight token=NONE bf=NONE', $this->request($engine, '/second'));
    }

    public function testBeforeStartFilterVarsForCurrentRequestAreKept(): void
    {
        $engine = $this->newEngine();
        $count = 0;
        $engine->before('start', function () use ($engine, &$count) {
            $count++;
            $engine->view()->set('bf', 'call' . $count);
        });
        $engine->route('GET /page', function () use ($engine) {
            $engine->render('show', ['token' => 'T']);
        });

        $this->assertSame('site=NONE token=T bf=call1', $this->request($engine, '/page'));
        $this->assertSame('site=NONE token=T bf=call2', $this->request($engine, '/page'));
    }

    public function testVarsAreStillSharedWithinOneRequest(): void
    {
        $engine = $this->newEngine();
        $engine->route('GET /page', function () use ($engine) {
            $engine->render('show', ['token' => 'shared']);
            echo '|';
            $engine->render('component');
        });

        $this->assertSame('site=NONE token=shared bf=NONE|component:shared', $this->request($engine, '/page'));
        $this->assertSame('shared', $engine->view()->get('token'));
    }

    public function testLeakAfterExceptionInEarlierRequest(): void
    {
        $engine = $this->newEngine();
        $engine->set('flight.handle_errors', false);
        $engine->route('GET /boom', function () use ($engine) {
            $engine->view()->set('token', 'boom');
            throw new Exception('boom');
        });
        $engine->route('GET /second', function () use ($engine) {
            $engine->render('show');
        });

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/boom';
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        $level = ob_get_level();
        ob_start();
        try {
            $engine->start();
            ob_end_clean();
            $this->fail('Expected exception');
        } catch (Exception $e) {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertSame('site=NONE token=NONE bf=NONE', $this->request($engine, '/second'));
    }

    public function testCustomViewSubclassIsReset(): void
    {
        $engine = $this->newEngine();
        $engine->register('view', classes\CustomSubclassView::class);
        $engine->view()->path = $this->viewsPath;
        $engine->view()->set('site', 'Custom');
        $engine->route('GET /first', function () use ($engine) {
            $engine->render('show', ['token' => 'req1']);
        });
        $engine->route('GET /second', function () use ($engine) {
            $engine->render('show');
        });

        $this->assertSame('site=Custom token=req1 bf=NONE', $this->request($engine, '/first'));
        $this->assertSame('site=Custom token=NONE bf=NONE', $this->request($engine, '/second'));
    }

    public function testCustomViewClassWithGetVarsAndSetVarsIsReset(): void
    {
        $engine = $this->newEngine();
        $engine->register('view', classes\CustomStandaloneView::class);
        $engine->view()->path = $this->viewsPath;
        $engine->view()->set('site', 'Standalone');
        $engine->route('GET /first', function () use ($engine) {
            $engine->view()->set('token', 'req1');
            $engine->render('show');
        });
        $engine->route('GET /second', function () use ($engine) {
            $engine->render('show');
        });

        $this->assertSame('site=Standalone token=req1 bf=NONE', $this->request($engine, '/first'));
        $this->assertSame('site=Standalone token=NONE bf=NONE', $this->request($engine, '/second'));
    }

    public function testCustomViewClassWithoutKnownStorageStillWorks(): void
    {
        $engine = $this->newEngine();
        $engine->register('view', classes\CustomOpaqueView::class);
        $engine->route('GET /page', function () use ($engine) {
            $engine->render('show');
        });

        $this->assertSame('opaque', $this->request($engine, '/page'));
        $this->assertSame('opaque', $this->request($engine, '/page'));
    }
}
