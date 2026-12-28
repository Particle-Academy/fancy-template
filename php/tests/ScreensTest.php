<?php

declare(strict_types=1);

use FancyTemplate\Template;
use FancyTemplate\TemplateError;
use ParticleAcademy\Conformance\Conformance;

require_once __DIR__.'/runner.php';
require_once __DIR__.'/screens-fixtures.php';

function screenRows(): array
{
    $root = getenv('FANCY_TEMPLATE_SCREENS_ROOT') ?: dirname(__DIR__, 3).'/fancy-conformance';

    return screensFixtureCases($root);
}

it('runs exactly the authored screens inventory, with no missing extra or skipped row', function (): void {
    $inventory = json_decode(file_get_contents(dirname(__DIR__, 2).'/tests/fixtures/screens-inventory.json'), true, flags: JSON_THROW_ON_ERROR);
    $rows = screenRows();
    expect($inventory)->toHaveCount(249);
    expect(array_column($rows, 'id'))->toBe($inventory);
    expect(array_filter($rows, static fn (array $r): bool => ! empty($r['skip'])))->toBe([]);
});

it('matches the authored screens row', function (array $row): void {
    $actual = runTemplateCase($row);
    $wire = json_encode($actual, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    expect(Conformance::equals(json_decode($wire, true), $row['expected']))->toBeTrue($wire);
    expect(screenKindLayout(json_decode($wire)))->toBe(screenKindLayout($row['_wireExpected']));
})->with(static fn (): array => array_combine(array_column(screenRows(), 'id'), array_map(static fn (array $r): array => [$r], screenRows())));

it('does not cache an apps screen field permissions for the next call', function (): void {
    $template = ['fancyTemplate' => 1, 'writer' => 'fancy-screens', 'variables' => ['name' => ['type' => 'string']], 'document' => ['type' => 'heading', 'children' => ['{{ name }}']]];
    $options = ['screenFields' => ['heading' => [['path' => 'children.*', 'encode' => 'text']]]];
    expect(Template::render($template, ['name' => 'Ada'], $options))->toBe(['type' => 'heading', 'children' => ['Ada']]);
    try {
        Template::render($template, ['name' => 'Ada']);
        test()->fail('An earlier call must never grant field permission.');
    } catch (TemplateError $error) {
        expect($error->errorCode)->toBe('TOKEN_FORBIDDEN_FIELD');
    }
});

it('reads and refuses unsafe options in every screens api', function (string $operation): void {
    $template = ['fancyTemplate' => 1, 'writer' => 'fancy-screens', 'document' => ['type' => 'heading']];
    $options = ['screenFields' => ['heading' => [['path' => 'props.href', 'encode' => 'text']]]];
    try {
        match ($operation) {
            'inspect' => Template::inspect($template, $options),
            'validateData' => Template::validateData($template, [], $options),
            'preview' => Template::preview($template, $options),
            'render' => Template::render($template, [], $options),
        };
        test()->fail('Unsafe screen options must be refused.');
    } catch (TemplateError $error) {
        expect($error->errorCode)->toBe('OPTION_FIELDS');
        expect($error->path)->toBe('/screenFields/heading/0/path');
    }
})->with(['inspect', 'validateData', 'preview', 'render']);

it('uses its own list after an earlier permissive inspect', function (): void {
    $template = ['fancyTemplate' => 1, 'writer' => 'fancy-screens', 'variables' => ['name' => ['type' => 'string']], 'document' => ['type' => 'heading', 'children' => ['{{ name }}']]];
    expect(Template::inspect($template, ['screenFields' => ['heading' => [['path' => 'children.*', 'encode' => 'text']]]])['ok'])->toBeTrue();
    try {
        Template::render($template, ['name' => 'Ada']);
        test()->fail('An earlier inspect must not grant rendering permission.');
    } catch (TemplateError $error) {
        expect($error->errorCode)->toBe('TOKEN_FORBIDDEN_FIELD');
    }
});

it('writes positive zero for both data and literal value fields', function (): void {
    $template = ['fancyTemplate' => 1, 'writer' => 'fancy-screens', 'variables' => ['n' => ['type' => 'number']], 'document' => ['type' => 'table', 'props' => ['rows' => [['{{ n }}', -0.0]]]]];
    $document = Template::render($template, ['n' => -0.0], ['screenFields' => ['table' => [['path' => 'props.rows.*.*', 'encode' => 'value']]]]);
    foreach ($document['props']['rows'][0] as $number) {
        expect(fdiv(1.0, $number))->toBeGreaterThan(0);
    }
});

it('checks a real integer at the safe magnitude boundary', function (int $number): void {
    expect(is_int($number))->toBeTrue();
    $template = ['fancyTemplate' => 1, 'writer' => 'fancy-screens', 'variables' => ['n' => ['type' => 'number']], 'document' => ['type' => 'table', 'props' => ['rows' => [['{{ n }}']]]]];
    $options = ['screenFields' => ['table' => [['path' => 'props.rows.*.*', 'encode' => 'value']]]];
    if ($number === 9007199254740991) {
        expect(Template::render($template, ['n' => $number], $options)['props']['rows'][0][0])->toBe($number);

        return;
    }
    try {
        Template::render($template, ['n' => $number], $options);
        test()->fail('A real integer above the safe magnitude must be refused.');
    } catch (TemplateError $error) {
        expect($error->errorCode)->toBe('VALUE_UNSAFE_NUMBER');
        expect($error->path)->toBe('/document/props/rows/0/0');
    }
})->with([9007199254740991, 9007199254740992, -9007199254740992]);

it('reads a plain empty PHP data array as an object', function (string $operation): void {
    $document = ['type' => 'heading', 'children' => ['literal']];
    $template = ['fancyTemplate' => 1, 'writer' => 'fancy-screens', 'variables' => [], 'document' => $document];
    if ($operation === 'validateData') {
        expect(Template::validateData($template, []))->toBe([]);
    } elseif ($operation === 'preview') {
        expect(Template::preview($template))->toBe($document);
    } else {
        expect(Template::render($template, []))->toBe($document);
    }
})->with(['render', 'preview', 'validateData']);

it('reads an empty PHP object-variable array as an object through defaults', function (string $operation): void {
    $declaration = ['type' => 'object', 'properties' => ['label' => ['type' => 'string', 'default' => 'ready']]];
    if ($operation === 'preview') {
        $declaration['example'] = [];
    }
    $template = ['fancyTemplate' => 1, 'writer' => 'fancy-screens', 'variables' => ['item' => $declaration],
        'document' => ['type' => 'heading', 'children' => ['{{ item.label }}']]];
    $options = ['screenFields' => ['heading' => [['path' => 'children.*', 'encode' => 'text']]]];
    if ($operation === 'validateData') {
        expect(Template::validateData($template, ['item' => []], $options))->toBe([]);
    } else {
        $result = $operation === 'preview'
            ? Template::preview($template, $options)
            : Template::render($template, ['item' => []], $options);
        expect($result)->toBe(['type' => 'heading', 'children' => ['ready']]);
    }
})->with(['render', 'preview', 'validateData']);
