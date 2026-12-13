<?php

use App\Http\Controllers\Api\V1\NoAccessController;
use App\Listeners\Analytics\RecordContactDisclosure;
use App\Models\ActionLogEntry;
use App\Services\Analytics\ActionLogger;
use App\Services\Analytics\EventIngest;
use App\Services\Analytics\PartitionManager;
use App\Services\Analytics\ServerEvents;
use App\Services\Privacy\ErasureService;
use App\Telegram\Analytics\BotEvents;
use PhpParser\Node;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\Use_;
use PhpParser\Node\UseItem;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

$actionLogUsers = [
    BotEvents::class, EventIngest::class, ServerEvents::class, RecordContactDisclosure::class,
    NoAccessController::class, ErasureService::class, PartitionManager::class,
    ActionLogger::class, ActionLogEntry::class,
];

it('keeps analytics dependencies in the allowed application classes', function () use ($actionLogUsers): void {
    $app = dirname(__DIR__, 2).'/app';
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($app, FilesystemIterator::SKIP_DOTS));
    $botPaths = ['Telegram/', 'Services/Telegram/', 'Services/Delivery/', 'Jobs/Telegram/', 'Jobs/Delivery/', 'Jobs/Radar/'];
    $logClasses = [ActionLogger::class, ActionLogEntry::class];
    $botClasses = [...$logClasses, EventIngest::class, ServerEvents::class];
    $parser = (new ParserFactory)->createForHostVersion();
    $traverser = new NodeTraverser(new NameResolver);
    $finder = new NodeFinder;
    $violations = [];

    // Parse the candidate files individually so this check fits in the full suite's memory limit.
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $relative = substr($file->getPathname(), strlen($app) + 1);
        $class = 'App\\'.str_replace('/', '\\', substr($relative, 0, -4));
        $bot = array_any($botPaths, static fn (string $path): bool => str_starts_with($relative, $path));
        $forbidden = $bot && $class !== BotEvents::class ? $botClasses : $logClasses;

        if ((! $bot || $class === BotEvents::class) && in_array($class, $actionLogUsers, true)) {
            continue;
        }

        $source = file_get_contents($file->getPathname());
        if (preg_match('/ActionLogger|ActionLogEntry|EventIngest|ServerEvents/i', $source) !== 1) {
            continue;
        }

        $nodes = $traverser->traverse($parser->parse($source) ?? []);
        foreach ($finder->find($nodes, static fn (Node $node): bool => $node instanceof FullyQualified || $node instanceof GroupUse || $node instanceof Use_) as $node) {
            $dependencies = match (true) {
                $node instanceof FullyQualified => [$node->toString()],
                $node instanceof GroupUse => array_map(static fn (UseItem $item): string => $node->prefix.'\\'.$item->name, $node->uses),
                default => array_map(static fn (UseItem $item): string => $item->name->toString(), $node->uses),
            };

            foreach ($dependencies as $dependency) {
                if (in_array(strtolower($dependency), array_map(strtolower(...), $forbidden), true)) {
                    $violations[] = "{$relative}:{$node->getStartLine()} uses {$dependency}";
                }
            }
        }
    }

    expect($violations)->toBe([]);
});

it('rejects direct table and logger strings outside the allowlist', function () use ($actionLogUsers): void {
    $app = dirname(__DIR__, 2).'/app';
    $allowed = array_map(static fn (string $class): string => str_replace('\\', '/', substr($class, 4)).'.php', $actionLogUsers);
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($app, FilesystemIterator::SKIP_DOTS));

    foreach ($files as $file) {
        $relative = substr($file->getPathname(), strlen($app) + 1);
        if ($file->getExtension() !== 'php' || in_array($relative, $allowed, true)) {
            continue;
        }

        foreach (PhpToken::tokenize(file_get_contents($file->getPathname())) as $token) {
            if ($token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE])) {
                $literal = str_replace('\\\\', '\\', $token->text);
                $this->assertFalse(
                    (bool) preg_match('/user_action_log|Analytics\\\\(ActionLogger|EventIngest|ServerEvents)|Models\\\\ActionLogEntry/i', $literal),
                    "{$relative}:{$token->line} bypasses the action log allowlist.",
                );
            }
        }
    }
});
