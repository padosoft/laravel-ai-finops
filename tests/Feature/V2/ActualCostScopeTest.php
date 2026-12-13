<?php

declare(strict_types=1);

namespace Padosoft\LaravelAiFinOps\Tests\Feature\V2;

use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Padosoft\LaravelAiFinOps\Pricing\Cost\HttpUsageCaptureMiddleware;
use Padosoft\LaravelAiFinOps\Pricing\Cost\RawResponseCapture;
use Padosoft\LaravelAiFinOps\Tests\TestCase;
use Psr\Http\Message\ResponseInterface;

/** 2.0 point 3 — the actual-cost middleware only reads provider responses, never streams. */
class ActualCostScopeTest extends TestCase
{
    private const BODY = '{"id":"gen-1","usage":{"cost":0.0123,"prompt_tokens":100,"completion_tokens":50}}';

    /** @param array<string,mixed> $options */
    private function send(RawResponseCapture $capture, string $url, ResponseInterface $response, array $options = []): ResponseInterface
    {
        $handler = HttpUsageCaptureMiddleware::handler(fn () => $capture, false, ['openrouter.ai']);
        $next = static fn () => new FulfilledPromise($response);

        return $handler($next)(new Request('POST', $url), $options)->wait();
    }

    private function jsonResponse(): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], self::BODY);
    }

    public function test_responses_from_configured_hosts_and_subdomains_are_captured(): void
    {
        $capture = new RawResponseCapture;

        $returned = $this->send($capture, 'https://openrouter.ai/api/v1/chat/completions', $this->jsonResponse());
        $this->send($capture, 'https://eu.openrouter.ai/api/v1/chat/completions', $this->jsonResponse());

        $this->assertSame(self::BODY, (string) $returned->getBody(), 'body stays readable downstream');
        $this->assertEqualsWithDelta(0.0246, $capture->sumCost()['cost'], 1e-9);
    }

    public function test_other_hosts_are_never_read(): void
    {
        $capture = new RawResponseCapture;

        $this->send($capture, 'https://api.openai.com/v1/responses', $this->jsonResponse());
        $this->send($capture, 'https://openrouter.ai.evil.example/x', $this->jsonResponse());

        $this->assertTrue($capture->isEmpty());
    }

    public function test_streamed_requests_and_event_streams_are_passed_through_unread(): void
    {
        $capture = new RawResponseCapture;

        $this->send($capture, 'https://openrouter.ai/api/v1/chat/completions', $this->jsonResponse(), ['stream' => true]);
        $this->send($capture, 'https://openrouter.ai/api/v1/chat/completions', new Response(200, ['Content-Type' => 'text/event-stream'], self::BODY));

        $this->assertTrue($capture->isEmpty());
    }

    public function test_non_seekable_and_non_json_bodies_are_left_untouched(): void
    {
        $capture = new RawResponseCapture;

        $stream = new NoSeekStream(Utils::streamFor(self::BODY));
        $returned = $this->send($capture, 'https://openrouter.ai/x', new Response(200, ['Content-Type' => 'application/json'], $stream));
        $this->send($capture, 'https://openrouter.ai/x', new Response(200, ['Content-Type' => 'text/html'], self::BODY));

        $this->assertTrue($capture->isEmpty());
        $this->assertSame(self::BODY, (string) $returned->getBody(), 'a non-seekable stream is not consumed');
    }
}
