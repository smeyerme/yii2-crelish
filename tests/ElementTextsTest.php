<?php

/**
 * Texts of element definitions (tabs, groups, field labels, help texts, choices, the
 * titles inside jsonEditor schemas) shown in the CMS language from
 * messages/<lang>/elements.php of the project.
 *
 * Run with:  php tests/ElementTextsTest.php
 */

declare(strict_types=1);

require __DIR__ . '/shortlink/bootstrap.php';

use giantbits\crelish\components\CrelishDynamicModel;
use giantbits\crelish\components\CrelishElementTexts as Texts;

$app = shortLinkApp();
$root = sys_get_temp_dir() . '/crelish-element-texts-' . getmypid();
@mkdir("$root/messages/es", 0777, true);
@mkdir("$root/messages/de", 0777, true);
@mkdir("$root/workspace/elements", 0777, true);
file_put_contents("$root/messages/es/elements.php", '<?php return ' . var_export([
    'Allgemein' => 'General',
    'Titel' => 'Título',
    'Hotels' => 'Hoteles',
    'Kurztext für die Liste' => 'Texto breve para la lista',
    'Wird im Kalender gezeigt.' => 'Se muestra en el calendario.',
    'z. B. 17.–18.2.' => 'p. ej. 17–18/2',
    'Ja' => 'Sí',
    'Nein' => 'No',
    'Ausgebucht' => 'Completo',
    'Check-in' => 'Entrada',
    'Programm Tage' => 'Días del programa',
    'Status' => 'Estado',
    'Online' => 'En línea',
    'Veranstaltung' => 'Evento',
    'Veranstaltungen' => 'Eventos',
    'Leer' => '',
    'string' => 'cadena',
], true) . ';');
file_put_contents("$root/messages/de/elements.php", '<?php return ' . var_export(['Hotels' => 'Hotels', 'Check-in' => 'Anreise'], true) . ';');

$definition = json_decode(json_encode([
    'key' => 'probe',
    'label' => 'Veranstaltungen',
    'labelSingular' => 'Veranstaltung',
    'tabs' => [[
        'label' => 'Allgemein',
        'key' => 'general',
        'groups' => [['label' => 'Hotels', 'key' => 'hotels', 'fields' => ['title', 'state']]],
    ]],
    'fields' => [
        ['key' => 'title', 'label' => 'Titel', 'type' => 'textInput', 'helpText' => 'Wird im Kalender gezeigt.', 'placeholder' => 'z. B. 17.–18.2.', 'rules' => [['string', ['max' => 128]]]],
        ['key' => 'soldout', 'label' => 'Leer', 'type' => 'dropDownList', 'items' => ['1' => 'Ja', '0' => 'Nein']],
        ['key' => 'state', 'label' => 'Status', 'type' => 'dropDownList', 'items' => ['2' => 'Online']],
        ['key' => 'hotel_configuration', 'label' => 'Hotels', 'type' => 'jsonEditorNew', 'schema' => [
            'type' => 'object',
            'title' => 'Hotels',
            'properties' => [
                'checkIn' => ['type' => 'string', 'title' => 'Check-in', 'description' => 'Kurztext für die Liste', 'default' => 'Titel'],
                'days' => ['type' => 'array', 'title' => 'Programm Tage', 'items' => ['type' => 'string', 'title' => 'Titel']],
                'mode' => ['type' => 'string', 'enum' => ['full', 'open'], 'options' => ['enum_titles' => ['Ausgebucht', 'Offen']]],
                'title' => ['type' => 'string', 'title' => 'Titel'],
            ],
        ]],
    ],
]), false);

Texts::reset();
Yii::setAlias('@app', $root);

echo "Spanish CMS\n";
$es = Texts::translate($definition, 'es');
check('element label', 'Eventos', $es->label);
check('singular label', 'Evento', $es->labelSingular);
check('tab label', 'General', $es->tabs[0]->label);
check('group label', 'Hoteles', $es->tabs[0]->groups[0]->label);
check('field label', 'Título', $es->fields[0]->label);
check('help text', 'Se muestra en el calendario.', $es->fields[0]->helpText);
check('placeholder', 'p. ej. 17–18/2', $es->fields[0]->placeholder);
check('dropdown choices', ['1' => 'Sí', '0' => 'No'], (array)$es->fields[1]->items);
check('an empty translation keeps the text', 'Leer', $es->fields[1]->label);
check('schema title', 'Hoteles', $es->fields[3]->schema->title);
check('schema property title', 'Entrada', $es->fields[3]->schema->properties->checkIn->title);
check('schema description', 'Texto breve para la lista', $es->fields[3]->schema->properties->checkIn->description);
check('schema enum titles', ['Completo', 'Offen'], $es->fields[3]->schema->properties->mode->options->enum_titles);
check('a property named "title" is still a schema', 'Título', $es->fields[3]->schema->properties->title->title);
check('array items keep their schema type', 'string', $es->fields[3]->schema->properties->days->items->type);
check('array items title', 'Título', $es->fields[3]->schema->properties->days->items->title);

echo "\nWhat stays\n";
check('keys', 'title', $es->fields[0]->key);
check('types', 'string', $es->fields[3]->schema->properties->checkIn->type);
check('defaults (content, not interface)', 'Titel', $es->fields[3]->schema->properties->checkIn->default);
check('enum values', ['full', 'open'], $es->fields[3]->schema->properties->mode->enum);
check('rules', 'string', $es->fields[0]->rules[0][0]);
check('group field list', ['title', 'state'], $es->tabs[0]->groups[0]->fields);
check('the definition passed in is not changed', 'Titel', $definition->fields[0]->label);

echo "\nOther languages\n";
check('German file: English label made German', 'Anreise', Texts::translate($definition, 'de')->fields[3]->schema->properties->checkIn->title);
check('German file: missing entry keeps the text', 'Titel', Texts::translate($definition, 'de')->fields[0]->label);
check('no file for the language: unchanged', 'Titel', Texts::translate($definition, 'fr')->fields[0]->label);
check('region falls back to the language (es-ES)', 'Título', Texts::translate($definition, 'es-ES')->fields[0]->label);
check('single text', 'Hoteles', Texts::text('Hotels', 'es'));
check('default language is the application language', 'Hotels', Texts::text('Hotels'));
Yii::$app->language = 'es';
check('application language es', 'Hoteles', Texts::text('Hotels'));
Yii::$app->language = 'en';

echo "\nCollecting the texts to translate\n";
$texts = Texts::collect($definition);
foreach (['Veranstaltungen', 'Veranstaltung', 'Allgemein', 'Hotels', 'Titel', 'Wird im Kalender gezeigt.', 'z. B. 17.–18.2.', 'Ja', 'Nein', 'Check-in', 'Kurztext für die Liste', 'Ausgebucht', 'Offen', 'Programm Tage'] as $t) {
    check("collects '$t'", true, in_array($t, $texts, true));
}
check('each text once', count($texts), count(array_unique($texts)));
foreach (['probe', 'general', 'textInput', 'string', 'full', 'object', 'hotel_configuration'] as $t) {
    check("does not collect '$t'", false, in_array($t, $texts, true));
}

echo "\nThe CMS loads definitions translated\n";
file_put_contents("$root/workspace/elements/probe.json", json_encode($definition));
Yii::$app->language = 'es';
$loaded = CrelishDynamicModel::loadElementDefinition('probe');
check('loaded: tab', 'General', $loaded->tabs[0]->label);
check('loaded: field', 'Título', $loaded->fields['title']->label);
check('loaded: core field label', 'Estado', $loaded->fields['state']->label);
$raw = CrelishDynamicModel::loadRawElementDefinition('probe');
check('raw: untranslated', 'Titel', $raw->fields['title']->label);
check('raw: core fields included', true, isset($raw->fields['uuid'], $raw->fields['created']));
Yii::$app->language = 'en';

array_map('unlink', array_merge(glob("$root/messages/*/elements.php") ?: [], glob("$root/workspace/elements/*.json") ?: []));
shortLinkDone();
