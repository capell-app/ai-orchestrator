<?php

declare(strict_types=1);

use BladeUI\Icons\Factory as IconFactory;
use BladeUI\Icons\IconsManifest;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\Engines\CompilerEngine;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Factory;
use Illuminate\View\FileViewFinder;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

// Renders the assistant of the admin without a database, for the browser test. The first argument is the mark of the sign-in.
$root = dirname(__DIR__, 4);
$package = dirname(__DIR__, 2);
$cache = sys_get_temp_dir() . '/assistant-blade-' . bin2hex(random_bytes(8));
mkdir($cache);
$files = new Filesystem;
$app = new Application($root);
Container::setInstance($app);
Facade::setFacadeApplication($app);
$app->instance('config', new Repository(['app' => ['locale' => 'en', 'fallback_locale' => 'en']]));
$app->instance('events', new Dispatcher($app));
$loader = new FileLoader($files, $package . '/resources/lang');
$loader->addNamespace('capell-ai-orchestrator', $package . '/resources/lang');
$app->instance('translator', new Translator($loader, 'en'));
$icons = new IconFactory($files, new IconsManifest($files, $cache . '/icons.php'));
$icons->add('heroicons', ['path' => $root . '/vendor/blade-ui-kit/blade-heroicons/resources/svg', 'prefix' => 'heroicon']);
$app->instance(IconFactory::class, $icons);
$blade = new BladeCompiler($files, $cache);
$blade->directive('svg', static fn (string $expression): string => "<?php echo svg({$expression})->toHtml(); ?>");
$engines = new EngineResolver;
$engines->register('blade', static fn (): CompilerEngine => new CompilerEngine($blade, $files));
$finder = new FileViewFinder($files, [$package . '/resources/views']);
$finder->addNamespace('capell-ai-orchestrator', $package . '/resources/views');
$views = new Factory($engines, $finder, $app->make('events'));
$views->setContainer($app);
$views->share('__env', $views);

try {
    echo json_encode([
        'button' => $views->make('capell-ai-orchestrator::assistant.button')->render(),
        'script' => $files->get($package . '/resources/js/assistant.js'),
        'forget' => $files->get($package . '/resources/js/assistant-forget.js'),
        'panel' => $views->make('capell-ai-orchestrator::assistant.panel', [
            'place' => 'admin',
            'session' => $argv[1] ?? 'first-sign-in',
            'signOutUrl' => '/admin/logout',
            'note' => 'A note.',
            'ask' => 'Ask or find something',
            'reading' => 'Reading your question',
            'sent' => 'What is sent.',
            'examples' => ['Find the contact page'],
        ])->render(),
    ], JSON_THROW_ON_ERROR);
} finally {
    $files->deleteDirectory($cache);
}
