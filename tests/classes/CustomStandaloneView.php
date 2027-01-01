<?php

declare(strict_types=1);

namespace tests\classes;

class CustomStandaloneView
{
    public string $path = '';
    public string $extension = '.php';
    public bool $restrictToPath = false;

    /** @var array<string, mixed> */
    private array $vars = [];

    /** @return array<string, mixed> */
    public function getVars(): array
    {
        return $this->vars;
    }

    /** @param array<string, mixed> $vars */
    public function setVars(array $vars): void
    {
        $this->vars = $vars;
    }

    /**
     * @param string|array<string, mixed> $key
     * @param mixed $value
     */
    public function set($key, $value = null): self
    {
        $this->vars[$key] = $value;
        return $this;
    }

    /** @param array<string, mixed>|null $data */
    public function render(string $file, ?array $data = null): void
    {
        $vars = array_merge($this->vars, $data ?? []);
        echo 'site=' . ($vars['site'] ?? 'NONE') . ' token=' . ($vars['token'] ?? 'NONE') . ' bf=NONE';
        $this->vars = $vars;
    }
}
