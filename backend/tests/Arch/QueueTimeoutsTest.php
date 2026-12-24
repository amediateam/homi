<?php

use App\Jobs\Owner\WritePublicPhotos;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\Attributes\Timeout;
use Laravel\Horizon\ProvisioningPlan;
use Laravel\Horizon\SupervisorOptions;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/*
 * A job is given to a second worker once `retry_after` of the connection its worker reads has passed, although the
 * first one may still run it: every timeout stays below it (config/queue.php, `redis-long`). The jobs set their queue in
 * a constructor or in `viaQueue()`, so it is read from the source; a queue the test cannot tell fails it.
 */

pest()->extend(TestCase::class);

/** @return array<string, SupervisorOptions> `<environment> <supervisor>` => its options, as Horizon provisions them */
function queueTimeoutSupervisors(): array
{
    $supervisors = [];

    foreach (ProvisioningPlan::get('queue-timeouts-test')->parsed as $environment => $plan) {
        foreach ($plan as $name => $options) {
            $supervisors["{$environment} {$name}"] = $options;
        }
    }

    return $supervisors;
}

/** @return list<class-string> every queued class of the application */
function queueTimeoutClasses(): array
{
    $classes = [];

    foreach (Finder::create()->files()->name('*.php')->in(app_path())->contains('ShouldQueue') as $file) {
        $class = 'App\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());

        if (class_exists($class) && is_subclass_of($class, ShouldQueue::class) && ! (new ReflectionClass($class))->isAbstract()) {
            $classes[] = $class;
        }
    }

    sort($classes);

    return $classes;
}

/**
 * The queues the source of a class names in `onQueue(…)`, `viaQueue()` or `$queue`: a text, a configuration key or a
 * `QUEUE` constant.
 *
 * @param  class-string  $class
 * @return list<string>
 */
function queueTimeoutQueues(string $class): array
{
    $reflection = new ReflectionClass($class);
    $source = php_strip_whitespace((string) $reflection->getFileName());
    preg_match_all('/onQueue(\((?:[^()]++|(?1))*\))|function viaQueue\(\)[^{]*(\{[^}]*\})|\$queue = ([^;]+);/', $source, $places);
    $places = implode(' ', array_merge($places[1], $places[2], $places[3]));
    $queues = [];

    preg_match_all('/\'([^\']+)\'/', $places, $texts);

    foreach ($texts[1] as $text) {
        $queues[] = str_contains($text, '.') ? config($text) : $text;
    }

    preg_match_all('/(\w+)::QUEUE\b/', $places, $constants);

    foreach ($constants[1] as $owner) {
        $owner = $owner === 'self' ? $class : $reflection->getNamespaceName().'\\'.$owner;
        $queues[] = constant("{$owner}::QUEUE");
    }

    return array_values(array_unique(array_filter($queues, is_string(...))));
}

it('keeps every supervisor timeout below the retry_after of its connection', function (): void {
    $supervisors = queueTimeoutSupervisors();
    $late = array_filter($supervisors, fn (SupervisorOptions $options): bool => $options->timeout >= config("queue.connections.{$options->connection}.retry_after"));

    expect($supervisors)->not->toBeEmpty()
        ->and(array_keys($late))->toBe([]);
});

it('keeps every job timeout below the retry_after of the connection that runs it', function (): void {
    $classes = queueTimeoutClasses();
    $problems = [];

    foreach ($classes as $class) {
        $reflection = new ReflectionClass($class);
        $timeout = $reflection->getDefaultProperties()['timeout'] ?? null;
        $queues = queueTimeoutQueues($class);

        if ($reflection->hasMethod('timeout') || $reflection->getAttributes(Timeout::class) !== []) {
            $problems[] = "{$class}: its timeout is not a property, which this test cannot read";
        }

        if ($queues === []) {
            $problems[] = "{$class}: names no queue this test can read";
        }

        foreach ($queues as $queue) {
            $running = array_filter(queueTimeoutSupervisors(), fn (SupervisorOptions $options): bool => in_array($queue, explode(',', $options->queue), true));

            if ($running === []) {
                $problems[] = "{$class}: no supervisor runs the queue {$queue}";
            }

            foreach ($running as $name => $options) {
                // A job without a timeout of its own runs under the supervisor's.
                if (($timeout ?? $options->timeout) >= config("queue.connections.{$options->connection}.retry_after")) {
                    $problems[] = "{$class}: its timeout is not below the retry_after of {$options->connection} ({$name})";
                }
            }
        }
    }

    expect($classes)->toContain(WritePublicPhotos::class)
        ->and($problems)->toBe([]);
});

it('reads the same Redis queues through both connections, and dispatches to neither but redis', function (): void {
    $short = config('queue.connections.redis');
    $long = config('queue.connections.redis-long');

    expect(array_diff_key($long, ['retry_after' => true]))->toBe(array_diff_key($short, ['retry_after' => true]))
        ->and(array_values(array_unique(array_map(fn (SupervisorOptions $options): string => $options->connection, queueTimeoutSupervisors()))))->toEqualCanonicalizing(['redis', 'redis-long']);

    foreach (queueTimeoutClasses() as $class) {
        expect((new ReflectionClass($class))->getDefaultProperties()['connection'] ?? null)->toBeNull()
            ->and((string) file_get_contents((string) (new ReflectionClass($class))->getFileName()))->not->toContain('onConnection');
    }
});

it('gives the update of a killed worker back within 90 seconds, after its row may be claimed again', function (): void {
    foreach (queueTimeoutSupervisors() as $name => $options) {
        if (str_contains($name, 'supervisor-telegram')) {
            $retryAfter = config("queue.connections.{$options->connection}.retry_after");

            expect($retryAfter)->toBeLessThanOrEqual(90)
                ->and($retryAfter)->toBeGreaterThan(config('telegram.updates.processing_timeout'));
        }
    }
});
