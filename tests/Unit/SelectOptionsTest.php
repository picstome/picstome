<?php

use App\Support\SelectOptions;

it('parses native select markup into styled options', function () {
    $options = SelectOptions::fromHtml(<<<'HTML'
        <option value="">No photoshoot</option>
        <hr />
        <option value="12">Ana &amp; Luis · 2024</option>
        <option value="13">María</option>
    HTML);

    expect($options)->toBe([
        ['label' => 'No photoshoot', 'value' => ''],
        ['label' => 'Ana & Luis · 2024', 'value' => '12'],
        ['label' => 'María', 'value' => '13'],
    ]);
});

it('keeps the extra attributes of an option', function () {
    $options = SelectOptions::fromHtml('<option value="1" data-public="1" disabled>Picstome release</option>');

    expect($options[0])
        ->label->toBe('Picstome release')
        ->value->toBe('1')
        ->and($options[0]['data-public'])->toBe('1')
        ->and($options[0]['disabled'])->toBeTrue();
});

it('turns an optgroup into a group of options', function () {
    $options = SelectOptions::fromHtml(<<<'HTML'
        <option value="">No template</option>
        <optgroup label="My templates">
            <option value="1">My release</option>
        </optgroup>
        <optgroup label="Picstome contract templates">
            <option value="2" data-public="1">Picstome release</option>
        </optgroup>
    HTML);

    expect($options)->toHaveCount(3)
        ->and($options[0]['value'])->toBe('')
        ->and($options[1]['label'])->toBe('My templates')
        ->and($options[1]['value'])->toBe([['label' => 'My release', 'value' => '1']])
        ->and($options[2]['label'])->toBe('Picstome contract templates')
        ->and($options[2]['value'][0]['data-public'])->toBe('1');
});

it('drops an empty optgroup, which nothing could be picked from', function () {
    $options = SelectOptions::fromHtml('<optgroup label="Empty"></optgroup><option value="1">One</option>');

    expect($options)->toBe([['label' => 'One', 'value' => '1']]);
});

it('falls back to the label when an option has no value', function () {
    $options = SelectOptions::fromHtml('<option>untitled</option>');

    expect($options[0]['value'])->toBe('untitled');
});

it('counts the choices without the empty reset row', function () {
    $options = [
        ['label' => 'All', 'value' => ''],
        ['label' => 'Draft', 'value' => 'draft'],
        ['label' => 'Sent', 'value' => 'sent'],
    ];

    expect(SelectOptions::choices($options))->toBe(2);
});

it('counts the choices inside groups', function () {
    $options = [
        ['label' => 'Mine', 'value' => [['label' => 'A', 'value' => '1'], ['label' => 'B', 'value' => '2']]],
        ['label' => 'Theirs', 'value' => [['label' => 'C', 'value' => '3']]],
    ];

    expect(SelectOptions::choices($options))->toBe(3);
});

it('returns nothing for empty markup', function () {
    expect(SelectOptions::fromHtml(''))->toBe([])
        ->and(SelectOptions::fromHtml('   '))->toBe([])
        ->and(SelectOptions::fromHtml('<hr />'))->toBe([]);
});
