#!/usr/bin/env php
<?php

declare(strict_types=1);

// Optional adapter for a local chat-completions service. No account or remote URL.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
$request = json_decode(stream_get_contents(STDIN), true, 8, JSON_THROW_ON_ERROR);
$instructions = <<<'TEXT'
Return a single JSON object, with version 2, a short title, and the fields below.
For application tasks use type "application", a PascalCase group title, and items with a screen type and unique PascalCase module label.
For module tasks use type "module" and items, a list of objects with label, required (boolean) and type.
Allowed field types are Short text, Whole number, Amount, Email, Paragraph, Date, Checkbox, Switch.
Use unique, concise English labels and never use ID.
For template tasks use type "template" and items, a list of objects with type and text.
Allowed layer types are Title, Heading, Text, Badge, Callout, Quote and Divider.
For other tasks use type "answer" and text, a plain text answer. Never include markdown fences around the JSON.
TEXT;
$port = filter_var(getenv('STUDIO_MODEL_PORT') ?: 8080, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1,'max_range' => 65535]]);
if (!$port) {
    exit(1);
}
// Structured output keeps small local models within the Studio interchange format.
$type = in_array($request['task'], ['application', 'module', 'template'], true) ? $request['task'] : 'answer';
$object = static fn(array $properties) => [
    'type' => 'object','properties' => $properties,'required' => array_keys($properties),'additionalProperties' => false,
];
$string = ['type' => 'string', 'minLength' => 1, 'maxLength' => 80];
$props = ['version' => ['const' => 2], 'type' => ['const' => $type], 'title' => $string];
if ($type === 'answer') {
    $props['text'] = ['type' => 'string','minLength' => 1,'maxLength' => 512];
} else {
    $item = $type === 'module'
        ? ['type' => ['enum' => ['Short text','Whole number','Amount','Email','Paragraph','Date','Checkbox','Switch']], 'label' => $string, 'required' => ['type' => 'boolean']]
        : ['type' => ['enum' => ['Title','Heading','Text','Badge','Callout','Quote','Divider']], 'text' => $string];
    if ($type === 'application') {
        $item = ['type' => ['enum' => ['Contacts','Orders','Quotations','Invoices','Payments','Inventory','Support tickets','Appointments']], 'label' => $string];
    }
    $props['items'] = ['type' => 'array','minItems' => 1,'maxItems' => 8,'items' => $object($item)];
}
$client = curl_init("http://127.0.0.1:$port/v1/chat/completions");
curl_setopt_array($client, [CURLOPT_HTTPHEADER => ['Content-Type: application/json'],CURLOPT_PROXY => '',CURLOPT_TIMEOUT => 120,
    CURLOPT_RETURNTRANSFER => true,CURLOPT_POSTFIELDS => json_encode([
        'model' => getenv('STUDIO_MODEL') ?: 'local',
        'messages' => [['role' => 'system','content' => $instructions],['role' => 'user','content' => $request['task'] . "\n" . $request['prompt']]],
        'temperature' => 0.1, 'max_tokens' => 1200,
        'response_format' => ['type' => 'json_schema','json_schema' => ['name' => 'starter','strict' => true,'schema' => $object($props)]],
    ], JSON_THROW_ON_ERROR)]);
$body = curl_exec($client);
if (!$body || curl_getinfo($client, CURLINFO_RESPONSE_CODE) !== 200) {
    exit(1);
}
echo json_decode($body, true, 32, JSON_THROW_ON_ERROR)['choices'][0]['message']['content'] ?? '';
