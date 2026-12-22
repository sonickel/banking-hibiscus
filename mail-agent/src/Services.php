<?php

declare(strict_types=1);

namespace MailAgent;

use MailAgent\Api\ServerClient;
use MailAgent\Extract\OllamaExtractor;
use MailAgent\Extract\ReceiptBuilder;
use MailAgent\Index\Indexer;
use MailAgent\Index\Store;
use MailAgent\Match\Matcher;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Baut die Teile des Dienstes zusammen (ohne Framework-Container). */
final class Services
{
    private ?Store $store = null;
    private ?HttpClientInterface $http = null;
    private OllamaExtractor|false|null $llm = null;

    public function __construct(private readonly Config $config)
    {
    }

    public function store(): Store
    {
        return $this->store ??= new Store($this->config->stateDir);
    }

    public function http(): HttpClientInterface
    {
        return $this->http ??= HttpClient::create(['headers' => ['User-Agent' => 'banking-mail-agent']]);
    }

    public function server(): ServerClient
    {
        return new ServerClient($this->http(), $this->config->serverUrl, $this->config->token);
    }

    public function indexer(): Indexer
    {
        return new Indexer($this->store(), $this->config);
    }

    /** Ollama, falls erreichbar und das Modell geladen ist; sonst null (dann nur feste Parser). */
    public function llm(): ?OllamaExtractor
    {
        if (null === $this->llm) {
            $this->llm = false;
            if (null !== $this->config->ollamaUrl) {
                $x = new OllamaExtractor($this->http(), $this->config->ollamaUrl, $this->config->ollamaModel, $this->config->ollamaTimeout);
                $this->llm = $x->available() ? $x : false;
            }
        }

        return $this->llm ?: null;
    }

    public function agent(?OllamaExtractor $llm, bool $dryRun = false): Agent
    {
        return new Agent(
            $this->store(),
            new Matcher($this->store(), $this->config->merchants()),
            new ReceiptBuilder($this->config->merchants(), $llm),
            $dryRun ? null : $this->server(),
        );
    }
}
