<?php

declare(strict_types=1);

namespace tests\classes;

class CustomOpaqueView
{
    public string $path = '';
    public string $extension = '.php';
    public bool $restrictToPath = false;

    /** @param array<string, mixed>|null $data */
    public function render(string $file, ?array $data = null): void
    {
        echo 'opaque';
    }
}
