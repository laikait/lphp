<?php

declare(strict_types=1);

/** Validate the declarative parts of a record screen before emitting PHP. */
final class RecordRules
{
    public static function compile(array $input): array
    {
        $fields = array_column($input['fields'], null, 'name');
        $links = $calculations = $actions = $workflows = [];
        $visiting = [];
        $visit = static function (string $name) use (&$visit, &$visiting, &$calculations, $fields): void {
            $field = $fields[$name] ?? [];
            if (!in_array($field['type'] ?? '', ['integer','decimal'], true)
                || ($field['type'] === 'decimal' && (int) $field['scale'] > 2)
                || !empty($field['writeRole']) || !empty($field['condition'])) {
                throw new InvalidArgumentException("Use a whole number or amount with up to two decimals for $name.");
            }
            if (empty($field['formula']) && !($field['editable'] ?? true)) {
                throw new InvalidArgumentException("Formula input $name must be editable.");
            }
            if (isset($visiting[$name])) {
                throw new InvalidArgumentException("Circular formula at $name.");
            }
            if (empty($field['formula']) || isset($calculations[$name])) {
                return;
            }
            if ($field['type'] !== 'decimal' || (int) $field['scale'] !== 2 || ($field['editable'] ?? true) || empty($field['nullable'])) {
                throw new InvalidArgumentException("Calculated amounts must be nullable, read-only decimals with scale 2.");
            }
            $visiting[$name] = true;
            $formula = $field['formula'];
            $visit($formula['left']);
            $steps = $formula['steps'] ?? [];
            if (!array_is_list($steps) || count($steps) > 12) {
                throw new InvalidArgumentException('Use at most twelve extra calculation steps.');
            }
            foreach ([$formula, ...$steps] as $step) {
                if (!in_array($step['op'], ['+','-','*','/','%'], true)) {
                    throw new InvalidArgumentException('Choose an arithmetic operation.');
                }
                if (!preg_match('/^-?\d{1,10}(?:\.\d{1,2})?$/D', $step['right'])) {
                    $visit($step['right']);
                }
            }
            $calculations[$name] = $formula;
            unset($visiting[$name]);
        };
        foreach ($fields as $name => $field) {
            if (!empty($field['formula'])) {
                $visit($name);
            }
            if (!empty($field['relation'])) {
                $link = $field['relation'];
                if ($field['type'] !== 'bigInteger' || !preg_match('/^[a-z][a-z0-9_]*$/D', $link['table'])
                    || !preg_match('/^[a-z][a-z0-9_]*$/D', $link['display']) || $link['table'] === $input['table']
                    || (!empty($field['references']) && $field['references'] !== $link['table'])) {
                    throw new InvalidArgumentException("Invalid relationship for $name.");
                }
                unset($link['id']);
                $links[$name] = $link;
            }
        }
        foreach ($input['screen']['rules'] ?? [] as $rule) {
            // Canvas positions must not affect action IDs or generated logic.
            unset($rule['positions']);
            $field = $fields[$rule['target']] ?? [];
            $allowed = match ($field['widget'] ?? '') {
                'select','radio' => array_map('trim', explode(',', $field['choices'])),
                'toggle', 'checkbox' => ['0','1'],
                default => [],
            };
            $when = $rule['when'] ?? '';
            $approval = !empty($rule['approval']) && $rule['event']==='button' && $when===$rule['target']
                && !empty($rule['role']) && ($field['editable']??true)===false && in_array($rule['equals']??'', $allowed,true);
            if (!in_array($rule['value'], $allowed, true) || $rule['value'] === '' || (!$approval && !($field['editable'] ?? true))
                || !empty($field['condition']) || ($when !== '' && (!isset($fields[$when]) || !is_string($rule['equals']) || $rule['equals'] === ''))) {
                throw new InvalidArgumentException('Choose an unconditional choice, checkbox or switch field, a valid value and a complete condition.');
            }
            if (!empty($field['writeRole'])) {
                throw new InvalidArgumentException('Rules cannot assign a role-restricted field.');
            }
            $checks = $rule['checks'] ?? [];
            if (!is_array($checks) || !array_is_list($checks) || count($checks) > 7
                || !in_array($rule['combine'] ?? 'all', ['all', 'any'], true)
                || ($checks && ($rule['event'] === 'button' || $when === ''))) {
                throw new InvalidArgumentException('Use up to seven extra conditions on a conditional save rule.');
            }
            foreach ($checks as $check) {
                $source = $fields[$check['when'] ?? ''] ?? null;
                $op = $check['comparison'] ?? 'is';
                if (!$source || !empty($source['relation']) || !is_string($check['equals'] ?? null) || $check['equals'] === ''
                    || !in_array($op, ['is', 'is not', 'above', 'below'], true)
                    || (in_array($op, ['above', 'below'], true) && (!is_numeric($check['equals'])
                        || !in_array($source['type'], ['integer', 'bigInteger', 'decimal'], true)))) {
                    throw new InvalidArgumentException('Check the field, operator and value of each additional condition.');
                }
            }
            if ($rule['event'] === 'button') {
                $label = trim($rule['label']);
                if ($label === '' || strlen($label) > 80 || in_array($label, array_column($actions, 'label'), true)) {
                    throw new InvalidArgumentException('Give each action a distinct label of up to 80 bytes.');
                }
                $rule['label'] = $label;
                $actions[substr(hash('sha256', serialize($rule)), 0, 16)] = $rule;
            } elseif (in_array($rule['event'], ['create','update','save'], true)) {
                if (!in_array($rule['comparison'] ?? 'is', ['is','is not','above','below'], true)
                    || (in_array($rule['comparison'] ?? '', ['above','below'], true)
                        && (!is_numeric($rule['equals']) || !in_array($fields[$when]['type'] ?? '', ['integer','bigInteger','decimal'], true)))) {
                    throw new InvalidArgumentException('Choose a numeric field and value for above or below.');
                }
                if (($rule['otherwise'] ?? '') !== '' && ($when === '' || !in_array($rule['otherwise'], $allowed, true))) {
                    throw new InvalidArgumentException('Choose a valid alternate value for the conditional workflow.');
                }
                $workflows[] = $rule;
            } else {
                throw new InvalidArgumentException('Choose a workflow trigger.');
            }
        }
        return compact('links','calculations','actions','workflows');
    }
}
