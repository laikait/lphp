<?php

declare(strict_types=1);

namespace App\Engine\Presentation;

/**
 * @internal Keep rendering and validation in agreement about the submitted IDs.
 * @phpstan-type Item array{value:string,label:string,disabled:bool}
 * @phpstan-type Group array{label:?string,disabled:bool,items:list<Item>}
 */
final class SelectOptions
{
    /** @var array<int|string,bool> */
    public array $enabled = [];
    /** @var list<Group> */
    private array $groups = [];

    /** @param array<int|string,mixed> $options */
    public function __construct(array $options = [])
    {
        foreach ($options as $key => $entry) {
            if (\is_string($entry) || (\is_array($entry) && \is_bool($entry['disabled'] ?? null) && isset($entry['label']))) {
                $this->groups[] = ['label' => null, 'disabled' => false, 'items' => [$this->item($key, $entry, false)]];
                continue;
            }
            if (!\is_array($entry)) {
                throw new \InvalidArgumentException('Expected a select label or group.');
            }
            $wrapped = \is_bool($entry['disabled'] ?? null) && isset($entry['options']);
            $disabled = $wrapped && $entry['disabled'];
            $children = $wrapped ? $entry['options'] : $entry;
            if (!\is_array($children)) {
                throw new \InvalidArgumentException('Group options must be an array.');
            }
            $items = [];
            foreach ($children as $value => $child) {
                $items[] = $this->item($value, $child, $disabled);
            }
            $this->groups[] = ['label' => (string) $key, 'disabled' => $disabled, 'items' => $items];
        }
    }

    /** @return Item */
    private function item(int|string $value, mixed $entry, bool $groupDisabled): array
    {
        $label = \is_array($entry) ? ($entry['label'] ?? null) : $entry;
        $disabled = \is_array($entry) ? ($entry['disabled'] ?? null) : false;
        if (!\is_string($label) || !\is_bool($disabled)) {
            throw new \InvalidArgumentException('Use a string or a label with a boolean disabled flag. Nested groups are unsupported.');
        }
        if (isset($this->enabled[$value])) {
            throw new \InvalidArgumentException('Select values must be unique across groups.');
        }
        $this->enabled[$value] = !$groupDisabled && !$disabled;

        return ['value' => (string) $value, 'label' => $label, 'disabled' => $disabled];
    }

    /** @param \Closure(string):string $translate
     * @return list<Group>
     */
    public function translated(\Closure $translate): array
    {
        $groups = $this->groups;
        foreach ($groups as $index => $group) {
            if ($group['label'] !== null) {
                $groups[$index]['label'] = $translate($group['label']);
            }
            $groups[$index]['items'] = \array_map(static fn(array $item): array => [
                'label' => $translate($item['label']), 'value' => $item['value'], 'disabled' => $item['disabled'],
            ], $group['items']);
        }
        return $groups;
    }
}
