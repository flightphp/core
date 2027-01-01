<?php

declare(strict_types=1);

namespace tests;

use flight\net\Request;
use flight\util\Collection;
use PHPUnit\Framework\TestCase;

/**
 * Regression tests for GHSA-ww83-jcg2-hp98: splitting multipart PUT/PATCH/DELETE bodies
 * must stay fast on long runs of "-" even when pcre.jit is off, and parse the same as before.
 */
class MultipartBoundarySplitSecurityTest extends TestCase
{
    /** @var resource|null */
    private $tmpfile = null;

    protected function tearDown(): void
    {
        if (is_resource($this->tmpfile) === true) {
            fclose($this->tmpfile);
        }
        $this->tmpfile = null;
    }

    private function makeRequest(string $method, string $contentType, string $body): Request
    {
        $this->tmpfile = tmpfile();
        $streamPath = stream_get_meta_data($this->tmpfile)['uri'];
        file_put_contents($streamPath, $body);

        return new Request([
            'url' => '/',
            'base' => '/',
            'method' => $method,
            'type' => $contentType,
            'stream_path' => $streamPath,
            'data' => new Collection(),
            'query' => new Collection(),
            'cookies' => new Collection(),
            'files' => new Collection(),
        ]);
    }

    /**
     * @param array<int, array{0: string, 1: string, 2?: array{filename: string, type: string}}> $parts
     */
    private function buildBody(string $boundary, array $parts, string $newline = "\r\n"): string
    {
        $body = '';
        foreach ($parts as $part) {
            $body .= '--' . $boundary . $newline;
            $body .= 'Content-Disposition: form-data; name="' . $part[0] . '"';
            if (isset($part[2]) === true) {
                $body .= '; filename="' . $part[2]['filename'] . '"' . $newline;
                $body .= 'Content-Type: ' . $part[2]['type'];
            }
            $body .= $newline . $newline . $part[1] . $newline;
        }

        return $body . '--' . $boundary . '--' . $newline;
    }

    public function testParsesFieldsFilesAndRepeatedNames(): void
    {
        $boundary = '----WebKitFormBoundary7MA4YWxkTrZu0gW';
        $body = $this->buildBody($boundary, [
            ['title', 'Hello'],
            ['tags', 'a'],
            ['tags', 'b'],
            ['upload', "line1\r\nline2", ['filename' => 'note.txt', 'type' => 'text/plain']],
        ]);

        foreach (['PUT', 'PATCH', 'DELETE'] as $method) {
            $request = $this->makeRequest($method, 'multipart/form-data; boundary=' . $boundary, $body);
            $this->assertSame(['title' => 'Hello', 'tags' => ['a', 'b']], $request->data->getData());
            $files = $request->files->getData();
            $this->assertSame('note.txt', $files['upload']['name']);
            $this->assertSame('text/plain', $files['upload']['type']);
            $this->assertSame("line1\r\nline2", file_get_contents($files['upload']['tmp_name']));
            fclose($this->tmpfile);
        }
    }

    public function testParsesLfLineEndingsAndQuotedBoundary(): void
    {
        $boundary = 'simple-boundary';
        $body = $this->buildBody($boundary, [
            ['a', 'one'],
            ['b', "two\nlines"],
        ], "\n");

        $request = $this->makeRequest('PUT', 'multipart/form-data; boundary="' . $boundary . '"', $body);

        $this->assertSame(['a' => 'one', 'b' => "two\nlines"], $request->data->getData());
    }

    public function testKeepsDashRunsInsideFieldValues(): void
    {
        $boundary = str_repeat('-', 60) . 'b';
        $value = 'start' . str_repeat('-', 500) . 'end--';
        $body = $this->buildBody($boundary, [['a', $value]]);

        $request = $this->makeRequest('PUT', 'multipart/form-data; boundary=' . $boundary, $body);

        $this->assertSame(['a' => $value], $request->data->getData());
    }

    public function testBoundaryMadeOnlyOfDashes(): void
    {
        $boundary = '------';
        $body = $this->buildBody($boundary, [
            ['a', 'one'],
            ['b', 'two'],
        ]);

        $request = $this->makeRequest('PATCH', 'multipart/form-data; boundary=' . $boundary, $body);

        $this->assertSame(['a' => 'one', 'b' => 'two'], $request->data->getData());
    }

    public function testBoundaryTextWithoutLeadingDashIsNotADelimiter(): void
    {
        $boundary = 'abc123';
        $body = $this->buildBody($boundary, [
            ['a', 'value with abc123 inside'],
        ]);

        $request = $this->makeRequest('PUT', 'multipart/form-data; boundary=' . $boundary, $body);

        $this->assertSame(['a' => 'value with abc123 inside'], $request->data->getData());
    }

    public function testLongDashRunParsesQuicklyWithPcreJitOff(): void
    {
        $previousJit = ini_get('pcre.jit');
        ini_set('pcre.jit', '0');

        try {
            $boundary = str_repeat('-', 60) . 'b';
            $dashes = str_repeat('-', 16384);
            $body = $this->buildBody($boundary, [['a', 'z' . $dashes . 'z']]);

            $start = microtime(true);
            $request = $this->makeRequest('PUT', 'multipart/form-data; boundary=' . $boundary, $body);
            $elapsed = microtime(true) - $start;

            $this->assertSame('z' . $dashes . 'z', $request->data['a']);
            // The old regex split took well over 10 seconds for this body with pcre.jit=0.
            // The linear split takes milliseconds, so 3 seconds leaves plenty of room on slow machines.
            $this->assertLessThan(3.0, $elapsed, 'multipart parsing took ' . $elapsed . ' s');
        } finally {
            if ($previousJit !== false) {
                ini_set('pcre.jit', $previousJit);
            }
        }
    }
}
