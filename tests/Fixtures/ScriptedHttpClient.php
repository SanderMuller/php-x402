<?php declare(strict_types=1);

namespace X402\Tests\Fixtures;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * Scripted PSR-18 inner — returns the next response in `$responses` for each
 * `sendRequest()` call. Records each request for post-hoc assertion.
 */
final class ScriptedHttpClient implements ClientInterface
{
    /** @var list<RequestInterface> */
    public array $sent = [];

    /**
     * @param  list<ResponseInterface>  $responses
     */
    public function __construct(public array $responses) {}

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->sent[] = $request;

        if ($this->responses === []) {
            throw new RuntimeException('ScriptedHttpClient ran out of responses.');
        }

        return array_shift($this->responses);
    }
}
