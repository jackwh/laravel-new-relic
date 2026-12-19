<?php

declare(strict_types=1);

use Illuminate\Foundation\Events\Terminating;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Log\Events\MessageLogged;
use JackWH\LaravelNewRelic\NewRelicTransactionHandler;
use Laravel\Octane\Events\RequestHandled;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Events\WorkerErrorOccurred;
use Laravel\Octane\Events\WorkerStarting;

beforeEach(function (): void {
    // The loggable stand-ins for the agent's functions log each call instead.
    require_once __DIR__ . '/../src/Helpers/LoggableNewRelicFunctions.php';

    $this->agentCalls = [];
    app('events')->listen(MessageLogged::class, function (MessageLogged $messageLogged): void {
        $this->agentCalls[] = $messageLogged->message;
    });

    app(NewRelicTransactionHandler::class)->octaneRequests();
});

/**
 * Assert that the agent calls contain the given fragments in this order.
 *
 * @param array<int, string> $agentCalls
 * @param array<int, string> $fragments
 */
function expectAgentCallsInOrder(array $agentCalls, array $fragments): void
{
    $position = 0;
    foreach ($fragments as $fragment) {
        $found = false;
        for (; $position < count($agentCalls); $position++) {
            if (str_contains($agentCalls[$position], $fragment)) {
                $found = true;
                $position++;
                break;
            }
        }

        expect($found)->toBeTrue("Missing agent call containing \"{$fragment}\" in order:\n" . implode("\n", $agentCalls));
    }
}

it('records each Octane request as its own web transaction', function (): void {
    event(new WorkerStarting(app()));
    $request = Request::create('/orders?token=secret', 'POST', server: ['HTTP_TRACEPARENT' => '00-trace-span-01']);

    event(new RequestReceived(app(), app(), $request));
    event(new RequestHandled(app(), $request, new Response('', 404)));
    event(new Terminating());

    expect(http_response_code())->toBe(404);
    expectAgentCallsInOrder($this->agentCalls, [
        'ended and ignored.',
        'started for application',
        'is a web transaction.',
        'accepted HTTP trace headers: traceparent',
        'set custom parameter "request.uri" to "/orders"',
        'set custom parameter "request.method" to "POST"',
        ' ended.',
    ]);
});

it('ends a transaction whose request failed in the worker', function (): void {
    event(new WorkerStarting(app()));
    event(new RequestReceived(app(), app(), Request::create('/')));

    event(new WorkerErrorOccurred(new RuntimeException('Worker failed'), app()));

    expect(http_response_code())->toBe(500);
    expectAgentCallsInOrder($this->agentCalls, ['started for application', 'noticed error "Worker failed"', ' ended.']);
});

it('leaves requests outside an Octane worker to the agent', function (): void {
    // Without WorkerStarting, as under PHP-FPM, where Laravel also fires Terminating.
    event(new Terminating());

    expect($this->agentCalls)->toBe([]);
});
