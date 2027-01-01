<?php

declare(strict_types=1);

use FancyTemplate\Filters;
use FancyTemplate\Template;
use FancyTemplate\TemplateError;
use Symfony\Component\Process\Process;

it('stops field construction at the escaped byte budget', function (string $format, int $calls): void {
    $process = new Process([PHP_BINARY, __DIR__.'/output-budget-probe.php', $format]);
    $process->mustRun();
    expect(json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR))->toBe(['code' => 'RENDER_TOO_LARGE', 'path' => '', 'calls' => $calls]);
})->with([['plain', 3], ['markdown', 3], ['html', 2]]);

it('bounds a join before constructing its output', function (): void {
    $error = null;
    try {
        Filters::apply(['name' => 'join', 'arg' => 'é'], ['é', 'é'], 5);
    } catch (TemplateError $e) {
        $error = $e;
    }
    expect($error?->errorCode)->toBe('RENDER_TOO_LARGE');
    expect(Filters::apply(['name' => 'join', 'arg' => 'é'], ['é', 'é'], 6))->toBe('ééé');
});

it('passes the remaining output budget through filters', function (): void {
    $template = ['fancyTemplate' => 1, 'writer' => 'fine-print', 'variables' => ['xs' => ['type' => 'array', 'items' => ['type' => 'string']], 'y' => ['type' => 'string']], 'document' => ['blocks' => [['type' => 'paragraph', 'runs' => [['text' => '{{xs|join:" / "}}{{y}}']]]]]];
    $error = null;
    try {
        Template::render($template, ['xs' => ['aa', 'bb', 'cc']], ['limits' => ['outputBytes' => 15]]);
    } catch (TemplateError $e) {
        $error = $e;
    }
    expect($error?->errorCode)->toBe('RENDER_TOO_LARGE');
    expect($error?->path)->toBe('');
});

it('keeps exact UTF-8 boundaries and accepted output unchanged', function (): void {
    $template = ['fancyTemplate' => 1, 'writer' => 'fine-print', 'variables' => ['x' => ['type' => 'string']], 'document' => ['blocks' => [['type' => 'paragraph', 'runs' => [['text' => '{{x}}.{{x}}']]]]]];
    expect(Template::render($template, ['x' => 'é'], ['limits' => ['outputBytes' => 14]]))->toBe(['blocks' => [['type' => 'paragraph', 'runs' => [['text' => 'é.é']]]]]);
    expect(fn () => Template::render($template, ['x' => 'é'], ['limits' => ['outputBytes' => 13]]))->toThrow(TemplateError::class);
});
