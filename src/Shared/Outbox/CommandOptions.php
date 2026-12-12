<?php

declare(strict_types=1);

namespace TeacherOS\Shared\Outbox;

use Hoelzle\Core\Application;
use Hoelzle\Core\Config\Config;

final readonly class CommandOptions
{
    private function __construct(public string $action, public array $values)
    {
    }

    public static function parse(array $arguments, array $actions, array $options): self
    {
        $action = array_shift($arguments) ?? $actions[0];
        if (!in_array($action, $actions, true)) {
            throw new \InvalidArgumentException('Ungueltige Aktion.');
        }
        $values = [];
        foreach ($arguments as $argument) {
            if (!preg_match('/^--([a-z-]+)=(.+)$/D', $argument, $match)
                || !in_array($match[1], $options, true) || array_key_exists($match[1], $values)) {
                throw new \InvalidArgumentException('Ungueltige oder doppelte Option.');
            }
            $values[$match[1]] = $match[2];
        }
        return new self($action, $values);
    }

    public function initialize(string $root): void
    {
        Application::initialize($root);
        $directory = $this->values['env-dir'] ?? $root;
        if (isset($this->values['env-dir']) && (!is_dir($directory) || !is_file($directory . '/.env'))) {
            throw new \InvalidArgumentException('Das Instanzverzeichnis mit .env fehlt.');
        }
        Config::load($directory);
    }

    public function limit(): int
    {
        $value = $this->values['limit'] ?? '100';
        if (!preg_match('/^[1-9][0-9]{0,3}$/D', $value) || (int) $value > 1000) {
            throw new \InvalidArgumentException('Limit muss zwischen 1 und 1000 liegen.');
        }
        return (int) $value;
    }
}
