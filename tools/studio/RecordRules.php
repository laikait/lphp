<?php

declare(strict_types=1);

/** Validate the declarative parts of a record screen before emitting PHP. */
final class RecordRules
{
    private static function branches(array $group, array $fields, int &$count, int $depth = 0): void
    {
        foreach (['yes','no'] as $edge) {
            $steps = $group[$edge] ?? [];
            if (!is_array($steps) || !array_is_list($steps) || ($steps && $edge === 'no' && ($group['reject'] ?? '') !== '')) {
                throw new InvalidArgumentException('Choose a failure branch or a rejection.');
            }
            foreach ($steps as $step) {
                if (++$count > 40 || $depth >= 4 || !is_array($step)) {
                    throw new InvalidArgumentException('Use at most 40 nested steps and four levels per workflow.');
                }
                $source = $fields[$step['when'] ?? ''] ?? [];
                $target = $fields[$step['target'] ?? ''] ?? [];
                $allowed = match ($target['widget'] ?? '') {
                    'select','radio'=>array_map('trim', explode(',', $target['choices'])),
                    'toggle','checkbox'=>['0','1'],
                    default=>[],
                };
                if (!$source || !empty($source['relation']) || !is_string($step['equals'] ?? null)
                    || $step['equals'] === '' || !in_array($step['comparison'] ?? '', ['is','is not'], true)
                    || !in_array($step['value'] ?? null, $allowed, true) || $step['value'] === ''
                    || !empty($target['writeRole']) || !empty($target['condition']) || !($target['editable'] ?? true)
                    || !is_string($step['reject'] ?? '') || strlen($step['reject'] ?? '') > 200) {
                    throw new InvalidArgumentException('Check nested conditions, assignments and rejection messages.');
                }
                self::branches($step, $fields, $count, $depth + 1);
            }
        }
    }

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
            if (isset($rule['branches'])) {
                $group = $rule['branches'];
                $passes = $group['passes'] ?? null;
                if ($rule['event'] === 'button' || !is_int($passes) || $passes < 1 || $passes > 10
                    || (!empty($group['no']) && ($rule['reject'] ?? '') !== '')) {
                    throw new InvalidArgumentException('Choose 1–10 passes on a save rule and one failure path.');
                }
                $count = 0;
                self::branches($group, $fields, $count);
            }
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
            $alternative = $rule['alternative'] ?? [];
            $extra = $alternative['checks'] ?? [];
            $reject = $rule['reject'] ?? '';
            if (!is_array($alternative) || !is_array($extra) || !array_is_list($extra) || count($extra) > 7
                || !in_array($alternative['combine'] ?? 'all', ['all','any'], true)
                || !is_string($reject) || strlen($reject) > 200 || ($reject !== '' && ($rule['otherwise'] ?? '') !== '')
                || (($extra || $reject !== '') && ($when === '' || $rule['event'] === 'button'))) {
                throw new InvalidArgumentException('Use a conditional save rule with up to seven alternative checks and either a fallback or a rejection.');
            }
            foreach ([...$checks, ...$extra] as $check) {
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
