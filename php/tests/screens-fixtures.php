<?php

declare(strict_types=1);

use ParticleAcademy\Conformance\Conformance;

/** Use the loader inventory, preserving JSON kinds at the consumer boundary. */
function screensFixtureCases(?string $root = null): array
{
    $root ??= Conformance::root();
    $rows = Conformance::cases('template/screens', $root);
    $wire = json_decode(file_get_contents($root.'/suites/template/screens/cases.json'), false, 512, JSON_THROW_ON_ERROR)->cases;
    foreach ($rows as $index => &$row) {
        if ($row['id'] !== $wire[$index]->id) {
            throw new RuntimeException('Screens wire inventory differs from the fixture loader.');
        }
        foreach (['template', 'data'] as $name) {
            if (property_exists($wire[$index]->input, $name)) {
                $row['input'][$name] = $wire[$index]->input->{$name};
            }
        }
        if (isset($wire[$index]->input->options) && $wire[$index]->input->options instanceof stdClass && property_exists($wire[$index]->input->options, 'screenFields')) {
            $row['input']['options']['screenFields'] = $wire[$index]->input->options->screenFields;
        }
        $row['_wireExpected'] = $wire[$index]->expected;
    }

    return $rows;
}

/** Values are compared by the shared comparator; this checks kinds and order. */
function screenKindLayout(mixed $value): array
{
    if ($value instanceof stdClass) {
        $entries = [];
        foreach (get_object_vars($value) as $key => $member) {
            $entries[] = [(string) $key, screenKindLayout($member)];
        }

        return ['object', $entries];
    }
    if (is_array($value)) {
        return ['list', array_map(screenKindLayout(...), $value)];
    }

    return ['scalar'];
}
