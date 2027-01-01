<?php

declare(strict_types=1);

namespace FancyTemplate {
    function strtoupper(string $value): string
    {
        $GLOBALS['output_budget_calls']++;

        return \strtoupper($value);
    }
}

namespace {
    use FancyTemplate\Template;
    use FancyTemplate\TemplateError;

    require __DIR__.'/../../vendor/autoload.php';
    $GLOBALS['output_budget_calls'] = 0;
    $format = $argv[1];
    $run = ['text' => '{{x|upper}}.{{x|upper}}.{{x|upper}}.{{x|upper}}'];
    if ($format !== 'plain') {
        $run = ['format' => $format] + $run;
    }
    $value = ['plain' => 'é', 'markdown' => '[', 'html' => '&'][$format];
    $template = ['fancyTemplate' => 1, 'writer' => 'fine-print', 'variables' => ['x' => ['type' => 'string']], 'document' => ['blocks' => [['type' => 'paragraph', 'runs' => [$run]]]]];
    if ($format !== 'plain') {
        $template['writer'] = 'dark-slide';
        $template['document'] = ['slides' => [['elements' => [['type' => 'text', 'format' => $format, 'content' => $run['text']]]]]];
    }
    try {
        Template::render($template, ['x' => $value], ['limits' => ['outputBytes' => ($format === 'plain' ? 9 : 4 + strlen($format)) + 6]]);
    } catch (TemplateError $e) {
        echo json_encode(['code' => $e->errorCode, 'path' => $e->path, 'calls' => $GLOBALS['output_budget_calls']]),"\n";
    }
}
