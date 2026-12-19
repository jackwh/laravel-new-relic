<?php

declare(strict_types=1);

namespace JackWH\LaravelNewRelic;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Events\Terminating;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Octane\Events\RequestHandled;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Events\RequestTerminated;
use Laravel\Octane\Events\WorkerErrorOccurred;
use Laravel\Octane\Events\WorkerStarting;

/**
 * This class handles an incoming request to the application,
 * and configures a transaction for it to send to New Relic.
 */
class NewRelicTransactionHandler
{
    /**
     * Header names of the New Relic and W3C trace context formats; the agent
     * reads no others.
     */
    private const TRACE_HEADERS = ['newrelic', 'traceparent', 'tracestate'];

    /**
     * Check if the New Relic extension is installed, and enabled for the
     * current environment.
     */
    public static function newRelicEnabled(): bool
    {
        // If we're running in a loggable environment, boot up the helper functions.
        if (app()->environment(config('new-relic.loggable'))) {
            require_once(__DIR__ . '/Helpers/LoggableNewRelicFunctions.php');

            return true;
        }

        return extension_loaded('newrelic')
            && app()->environment(config('new-relic.environments'));
    }

    /**
     * Configure New Relic to handle different types of Laravel requests and
     * actions.
     */
    public function configureNewRelic(): void
    {
        // Set up New Relic within a try/catch, so that if there's any misconfiguration,
        // we won't risk unexpectedly taking down a production server.
        try {
            $this->httpRequests();
            $this->octaneRequests();
            $this->cliRequests();
            $this->queueHandling();
            $this->artisanCommands();
            $this->scheduledTasks();
        } catch (\Throwable $throwable) {
            if (app()->environment(config('new-relic.loggable'))) {
                throw $throwable;
            }

            Log::error(
                'Error configuring New Relic: ' . $throwable->getMessage(),
                $throwable->getTrace()
            );
        }
    }

    /**
     * Configure New Relic for CLI requests to the application.
     */
    public function cliRequests(): void
    {
        if (!app()->runningInConsole()) {
            return;
        }

        // Apply our own early determination of the transaction name,
        // and tell New Relic this is a background job.
        app(NewRelicTransaction::class)
            ->setName(Str::before($this->getCommandString(), ' '))
            ->addParameter(
                'command',
                collect($this->getCommandArgs())->implode(' ')
            )
            ->background();
    }

    /**
     * Configure New Relic for HTTP requests to the application.
     */
    public function httpRequests(): void
    {
        if (app()->runningInConsole()) {
            return;
        }

        // Register the NewRelicMiddleware for HTTP requests
        if ($middleware = config('new-relic.http.middleware')) {
            app(Kernel::class)->pushMiddleware($middleware);
        }
    }

    /**
     * Configure New Relic for HTTP requests served by Laravel Octane.
     *
     * The agent records one transaction per PHP process, and an Octane worker
     * serves many requests in one process, so without this the whole worker is
     * one transaction. Each request gets its own transaction here instead; the
     * middleware names it as usual.
     */
    public function octaneRequests(): void
    {
        if (! class_exists(WorkerStarting::class)) {
            return;
        }

        // Listen only once a worker starts: Terminating also fires under PHP-FPM,
        // where the agent ends the transaction itself.
        app('events')->listen(
            WorkerStarting::class,
            static function (WorkerStarting $workerStarting): void {
                $events = $workerStarting->app['events'];

                $events->listen(RequestReceived::class, static function (RequestReceived $requestReceived): void {
                    // Drop the worker's idle time since the previous request.
                    newrelic_end_transaction(true);
                    newrelic_start_transaction(config('new-relic.app_name'));
                    newrelic_background_job(false);
                    // The status is process state in a worker; RequestHandled sets this request's.
                    http_response_code(200);

                    $request = $requestReceived->request;
                    $traceHeaders = [];
                    foreach (self::TRACE_HEADERS as $name) {
                        $value = $request->headers->get($name);
                        if ($value !== null) {
                            $traceHeaders[$name] = $value;
                        }
                    }

                    newrelic_accept_distributed_trace_headers($traceHeaders, 'HTTP');

                    // The agent records these itself only for a web SAPI. The path
                    // only: query strings can carry tokens and emails. Raw values,
                    // because getMethod() and getHost() throw on malformed input.
                    newrelic_add_custom_parameter('request.uri', $request->getPathInfo());
                    newrelic_add_custom_parameter('request.method', $request->getRealMethod());
                    newrelic_add_custom_parameter('request.headers.host', (string) $request->headers->get('host'));
                });

                // The agent reads the status from the SAPI, which Octane never sets.
                $events->listen(RequestHandled::class, static function (RequestHandled $requestHandled): void {
                    http_response_code($requestHandled->response->getStatusCode());
                });

                // Terminating (Laravel 11.18+) fires after the response is sent and
                // before terminable middleware and deferred callbacks, which then stay
                // outside the transaction, as under PHP-FPM.
                $events->listen(
                    class_exists(Terminating::class) ? Terminating::class : RequestTerminated::class,
                    static function (): void {
                        newrelic_end_transaction();
                    }
                );

                // A request that failed before termination.
                $events->listen(WorkerErrorOccurred::class, static function (WorkerErrorOccurred $workerErrorOccurred): void {
                    http_response_code(500);
                    newrelic_notice_error($workerErrorOccurred->exception->getMessage(), $workerErrorOccurred->exception);
                    newrelic_end_transaction();
                });
            }
        );
    }

    /**
     * Configure New Relic for Queue handling.
     */
    public function queueHandling(): void
    {
        if (! config('new-relic.queue.record_transactions', true)) {
            $this->agentQueueHandling();

            return;
        }

        /**
         * Before each job begins processing, start a new transaction.
         */
        app('queue')->before(
            function (JobProcessing $jobProcessing): void {
                if ($this->shouldIgnoreJob(
                    $jobProcessing->connectionName,
                    $jobProcessing->job->getQueue(),
                    $jobProcessing->job
                )) {
                    app(NewRelicTransaction::class)->ignore();

                    return;
                }

                // Start a new transaction for this job
                app(NewRelicTransaction::class)
                    ->start(config('new-relic.queue.prefix') . $jobProcessing->job->resolveName())
                    ->addParameter('queue', $jobProcessing->job->getQueue())
                    ->addParameter(
                        'connection',
                        $jobProcessing->connectionName
                    );
            }
        );

        /**
         * `JobAttempted` fires from a `finally` block in `Worker::process()`, so unlike
         * `JobProcessed` it also covers the exception, release, and max-attempts paths.
         * Without this, a failed job's transaction stays open until the next job on
         * that queue starts, and its recorded duration includes the worker's idle time.
         */
        app('events')->listen(
            JobAttempted::class,
            static function (JobAttempted $jobAttempted): void {
                // JobAttempted's $exception property is available from Laravel 13 onwards:
                if (isset($jobAttempted->exception)) {
                    newrelic_notice_error(
                        $jobAttempted->exception->getMessage(),
                        $jobAttempted->exception
                    );
                }

                app(NewRelicTransaction::class)->end();
            }
        );

        /**
         * `Worker::kill()` sends `SIGKILL` right after this event, which runs no
         * shutdown functions, so the transaction has to be closed here or it is
         * never sent to the daemon.
         */
        app('events')->listen(
            JobTimedOut::class,
            static function (): void {
                app(NewRelicTransaction::class)->end();
            }
        );
    }

    /**
     * Leave job transactions to the New Relic agent's own Laravel queue
     * instrumentation, and cover the two cases it misses.
     */
    public function agentQueueHandling(): void
    {
        /**
         * `Worker::kill()` sends `SIGKILL` right after this event, so the agent
         * never sends the job's transaction. Registered once the application has
         * booted, so that application listeners (e.g. one logging the timeout)
         * still write into the transaction before it is closed.
         */
        app()->booted(static function (): void {
            app('events')->listen(
                JobTimedOut::class,
                static function (): void {
                    newrelic_end_transaction();
                }
            );
        });

        /**
         * After each job the agent starts a transaction that only keeps its
         * hooks alive until the next job. Ignore the last one, or the worker's
         * idle time is recorded as one long transaction when it exits.
         */
        app('events')->listen(
            WorkerStopping::class,
            static function (): void {
                newrelic_ignore_transaction();
            }
        );
    }

    /**
     * Determine whether a queue connection, queue name, or job should be
     * ignored.
     */
    public function shouldIgnoreJob(
        ?string $connection = null,
        ?string $queue = null,
        ?Job $job = null,
    ): bool {
        if ($connection !== null && Str::is(
            config('new-relic.queue.ignore.connections'),
            $connection
        )) {
            return true;
        }

        if ($queue !== null && Str::is(
            config('new-relic.queue.ignore.queues'),
            $queue
        )) {
            return true;
        }

        return $job instanceof Job && Str::is(
            config('new-relic.queue.ignore.jobs'),
            $job::class
        );
    }

    /**
     * Configure New Relic for Artisan commands made to the application.
     */
    public function artisanCommands(): void
    {
        /**
         * When an Artisan command starts executing, begin a New Relic transaction.
         */
        app('events')->listen(
            CommandStarting::class,
            function (CommandStarting $commandStarting): void {
                if ($this->shouldIgnoreCommand($commandStarting->command)) {
                    app(NewRelicTransaction::class)->ignore();

                    return;
                }

                // End any previous transactions, as long as we're not still running in the same one,
                // then start a new transaction for this command.
                app(NewRelicTransaction::class)->start(
                    config(
                        'new-relic.artisan.prefix'
                    ) . $commandStarting->command
                )->addParameter(
                    'command',
                    collect($this->getCommandArgs())->implode(' ')
                );
            }
        );

        /**
         * When a command finishes executing, end the transaction with New Relic.
         */
        app('events')->listen(
            CommandFinished::class,
            static function (/*CommandFinished $commandFinished*/): void {
                app(NewRelicTransaction::class)->end();
            }
        );
    }

    /**
     * Determine whether an Artisan command should be ignored.
     */
    public function shouldIgnoreCommand(?string $command = null): bool
    {
        return $command !== null && Str::is(
            config('new-relic.artisan.ignore'),
            $command
        );
    }

    /**
     * Configure New Relic for scheduled tasks made by the application.
     */
    public function scheduledTasks(): void
    {
        /**
         * When a scheduled task starts executing, begin a New Relic transaction.
         */
        app('events')->listen(
            ScheduledTaskStarting::class,
            function (ScheduledTaskStarting $scheduledTaskStarting): void {
                if ($this->shouldIgnoreTask(
                    $scheduledTaskStarting->task->description ?: $scheduledTaskStarting->task->command
                )) {
                    app(NewRelicTransaction::class)->ignore();

                    return;
                }

                // End any previous transactions, as long as we're not still running in the same one,
                // then start a new transaction for this task.
                app(NewRelicTransaction::class)->start(
                    config('new-relic.scheduler.prefix') .
                    ($scheduledTaskStarting->task->description ?: $this->parseTaskCommand(
                        $scheduledTaskStarting->task->command ?? 'unknown'
                    ))
                )->addParameter(
                    'command',
                    collect($this->getCommandArgs())->implode(' ')
                );
            }
        );

        /**
         * When a scheduled task finishes, end the transaction with New Relic.
         */
        app('events')->listen(
            ScheduledTaskFinished::class,
            static function (/*ScheduledTaskFinished $scheduledTaskFinished*/): void {
                app(NewRelicTransaction::class)->end();
            }
        );
        app('events')->listen(
            ScheduledBackgroundTaskFinished::class,
            static function (
                /*ScheduledBackgroundTaskFinished $scheduledBackgroundTaskFinished*/
            ): void {
                app(NewRelicTransaction::class)->end();
            }
        );
    }

    /**
     * Determine whether a scheduled task should be ignored.
     */
    public function shouldIgnoreTask(?string $task = null): bool
    {
        return $task !== null && Str::is(
            config('new-relic.scheduler.ignore'),
            $task
        );
    }

    /**
     * Get any command arguments passed in to the current request.
     *
     * @return array<int, string>
     */
    protected function getCommandArgs(): array
    {
        return collect(request()->server())
            ->only('argv')
            ->flatten()
            ->toArray();
    }

    /**
     * Get any command arguments passed in to the current request, as a
     * formatted string.
     */
    protected function getCommandString(): string
    {
        $cmdName = trim(
            collect($this->getCommandArgs())->map(
                static fn (string $argument): string => Str::contains(
                    $argument,
                    '='
                )
                    ? (Str::before($argument, '=') . '=?')
                    : $argument
            )->implode(' ')
        );

        return ltrim(
            Str::remove([base_path(), 'artisan '], $cmdName, false),
            '/ '
        );
    }

    /**
     * Parse a command string for a scheduled task, returning it in a
     * simplified format.
     */
    protected function parseTaskCommand(string $taskCommand): string
    {
        $stringable = Str::of($taskCommand)
            ->afterLast("'artisan' ")
            ->afterLast("artisan ")
            ->trim("'/ ");

        return $stringable->contains(' ')
            ? $stringable->before(' ')->toString()
            : $stringable->toString();
    }

}
