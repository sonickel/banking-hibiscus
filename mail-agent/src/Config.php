<?php

declare(strict_types=1);

namespace MailAgent;

use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Yaml\Yaml;

/** Einstellungen aus .env/.env.local und config/agent.yaml (+ agent.local.yaml). */
final class Config
{
    /** @param array<string, mixed> $rules */
    public function __construct(
        public readonly string $serverUrl,
        public readonly string $token,
        public readonly ?string $profile,
        public readonly int $monthsBack,
        public readonly ?string $ollamaUrl,
        public readonly string $ollamaModel,
        public readonly int $ollamaTimeout,
        public readonly string $stateDir,
        public readonly array $rules,
    ) {
    }

    public static function load(string $baseDir): self
    {
        (new Dotenv())->usePutenv(false)->loadEnv($baseDir.'/.env', null, 'prod', [], false);
        $env = static fn (string $k, string $d = ''): string => trim((string) ($_ENV[$k] ?? $_SERVER[$k] ?? $d));

        $rules = Yaml::parseFile($baseDir.'/config/agent.yaml');
        if (is_file($baseDir.'/config/agent.local.yaml')) {
            // Listen werden ergänzt, Händlernamen ergänzt bzw. überschrieben
            foreach ((array) (Yaml::parseFile($baseDir.'/config/agent.local.yaml') ?? []) as $key => $value) {
                $rules[$key] = \is_array($value) && \is_array($rules[$key] ?? null)
                    ? (array_is_list($value) ? array_values(array_unique([...$rules[$key], ...$value])) : array_replace($rules[$key], $value))
                    : $value;
            }
        }
        $state = $env('STATE_DIR', 'var');
        if (!str_starts_with($state, '/')) {
            $state = $baseDir.'/'.$state;
        }

        return new self(
            serverUrl: rtrim($env('SERVER_URL', 'http://localhost:8080'), '/'),
            token: $env('AGENT_TOKEN'),
            profile: '' !== $env('THUNDERBIRD_PROFILE') ? $env('THUNDERBIRD_PROFILE') : null,
            monthsBack: max(1, min(36, (int) $env('MONTHS_BACK', '24'))),
            ollamaUrl: '' !== $env('OLLAMA_URL') ? rtrim($env('OLLAMA_URL'), '/') : null,
            ollamaModel: $env('OLLAMA_MODEL', 'qwen3.5:4b'),
            ollamaTimeout: max(10, (int) $env('OLLAMA_TIMEOUT', '180')),
            stateDir: $state,
            rules: $rules,
        );
    }

    /** @return list<string> */
    public function list(string $key): array
    {
        return array_values(array_map(static fn ($v) => mb_strtolower((string) $v), (array) ($this->rules[$key] ?? [])));
    }

    /** @return array<string, string> Teil der Absenderadresse => Händlername */
    public function merchants(): array
    {
        $out = [];
        foreach ((array) ($this->rules['merchants'] ?? []) as $k => $v) {
            $out[mb_strtolower((string) $k)] = (string) $v;
        }

        return $out;
    }
}
