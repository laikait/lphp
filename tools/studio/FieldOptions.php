<?php

declare(strict_types=1);

final class FieldOptions
{
    public static function compile(array $fields): array
    {
        $options = [];
        $choices = static fn($key)=>array_map('trim', explode(',', $fields[$key][4]['choices'] ?? ''));
        foreach ($fields as $key=>[$type, , , , $settings]) {
            $parent = $settings['dependsOn'] ?? '';
            $widget = $settings['widget'] ?? '';
            if ($parent !== '') {
                if ($key === $parent || $widget !== 'select' || ($fields[$parent][4]['widget'] ?? '') !== 'select'
                    || !empty($fields[$parent][4]['dependsOn']) || !empty($fields[$parent][4]['writeRole'])
                    || !empty($fields[$parent][4]['condition']) || !empty($settings['writeRole'])) {
                    throw new InvalidArgumentException("Choose an independent, editable parent dropdown for $key.");
                }
                $links = $settings['choiceParents'] ?? [];
                if (count($links) !== count($choices($key)) || array_diff($links, $choices($parent))) {
                    throw new InvalidArgumentException("Choose a parent option for each $key choice.");
                }
                $options[$key] = ['parent'=>$parent, 'values'=>array_combine($choices($key), $links)];
            }
            if ($widget === 'rows') {
                $columns = array_map('trim', explode(',', $settings['rowKeys'] ?? ''));
                if ($type !== 'text' || count($columns)>10 || count(array_unique($columns))!==count($columns)
                    || array_filter($columns, static fn($k)=>!preg_match('/^[a-z][a-z0-9_]{0,39}$/D', $k))) {
                    throw new InvalidArgumentException("Choose up to ten unique lowercase column names for $key.");
                }
                $options[$key] = ['columns'=>$columns];
            }
        }
        return $options;
    }
}
