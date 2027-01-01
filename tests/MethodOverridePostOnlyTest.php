<?php

declare(strict_types=1);

namespace tests;

use flight\Engine;
use flight\net\Request;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the opt-in flight.method_override_post_only setting (GHSA-v34j-rpvg-57cc).
 * The default stays the same: override still works on GET unless the setting is turned on.
 */
class MethodOverridePostOnlyTest extends TestCase
{
    protected function setUp(): void
    {
        $_SERVER = [];
        $_REQUEST = [];
        $_GET = [];
        $_POST = [];
        Request::$allowMethodOverride = true;
        Request::$methodOverridePostOnly = false;
    }

    protected function tearDown(): void
    {
        $_SERVER = [];
        $_REQUEST = [];
        Request::$allowMethodOverride = true;
        Request::$methodOverridePostOnly = false;
    }

    private function engineWithRoutes(?bool $postOnly): Engine
    {
        $_SERVER['REQUEST_URI'] = '/item';
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        $engine = new Engine();
        if ($postOnly !== null) {
            $engine->set('flight.method_override_post_only', $postOnly);
        }
        $engine->route('GET /item', function () {
            echo 'GET';
        });
        $engine->route('POST /item', function () {
            echo 'POST';
        });
        $engine->route('DELETE /item', function () {
            echo 'DELETE';
        });
        $engine->route('PUT /item', function () {
            echo 'PUT';
        });
        return $engine;
    }

    private function runEngine(Engine $engine): string
    {
        ob_start();
        $engine->start();
        return (string) ob_get_clean();
    }

    public function testDefaultStillHonorsOverrideOnGet(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_REQUEST['_method'] = 'DELETE';

        $this->assertSame('DELETE', $this->runEngine($this->engineWithRoutes(null)));
    }

    public function testSettingOffStillHonorsHeaderOverrideOnGet(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] = 'DELETE';

        $this->assertSame('DELETE', $this->runEngine($this->engineWithRoutes(false)));
    }

    public function testPostOnlyIgnoresRequestMethodFieldOnGet(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_REQUEST['_method'] = 'DELETE';

        $this->assertSame('GET', $this->runEngine($this->engineWithRoutes(true)));
    }

    public function testPostOnlyIgnoresHeaderOverrideOnGet(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] = 'DELETE';

        $this->assertSame('GET', $this->runEngine($this->engineWithRoutes(true)));
    }

    public function testPostOnlyStillHonorsOverrideOnPost(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['_method'] = 'PUT';
        $_REQUEST['_method'] = 'PUT';

        $this->assertSame('PUT', $this->runEngine($this->engineWithRoutes(true)));

        $this->setUp();
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] = 'DELETE';

        $this->assertSame('DELETE', $this->runEngine($this->engineWithRoutes(true)));
    }

    public function testPostOnlyRefreshesRequestBuiltBeforeStart(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/item';
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        $_REQUEST['_method'] = 'DELETE';

        $engine = new Engine();
        $engine->set('flight.method_override_post_only', true);
        // Built before start(), while the static flag is still the default
        $this->assertSame('DELETE', $engine->request()->method);

        $engine->route('GET /item', function () {
            echo 'GET';
        });
        $engine->route('DELETE /item', function () {
            echo 'DELETE';
        });

        $this->assertSame('GET', $this->runEngine($engine));
    }

    public function testAllowMethodOverrideFalseStillWins(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_REQUEST['_method'] = 'DELETE';

        $engine = $this->engineWithRoutes(true);
        $engine->set('flight.allow_method_override', false);

        $this->assertSame('POST', $this->runEngine($engine));
    }
}
