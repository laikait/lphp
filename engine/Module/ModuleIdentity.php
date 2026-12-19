<?php

declare(strict_types=1);

namespace App\Engine\Module;

/** An identity travels with the source tree. Old IDs remain reserved for deployed references. */
final class ModuleIdentity
{
    public const FILE = 'module.identity.json';

    /** @param list<string> $aliases */
    private function __construct(
        public readonly string $uuid,
        public readonly string $id,
        public readonly array $aliases,
    ) {}

    public static function uuid(): string
    {
        $bytes = \random_bytes(16);
        $bytes[6] = \chr((\ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = \chr((\ord($bytes[8]) & 0x3f) | 0x80);

        return \vsprintf('%s%s-%s-%s-%s-%s%s%s', \str_split(\bin2hex($bytes), 4));
    }

    public static function from(mixed $data): self
    {
        if (!\is_array($data) || !\is_string($data['uuid'] ?? null)
            || !\preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $data['uuid'])
            || !\is_array($data['aliases'] ?? null) || !\array_is_list($data['aliases'])) {
            throw new ModuleException('Invalid module identity. Check ' . self::FILE);
        }
        $names = [];
        foreach ([$data['id'] ?? null, ...$data['aliases']] as $id) {
            if (!\is_string($id) || !Dependency::isValidId($id) || \strlen($id) > 100
                || \in_array($id, [ModuleDefinition::SHARED, ...ModuleDiscovery::CORE], true)
                || isset($names[\strtolower($id)])) {
                throw new ModuleException('Invalid, reserved or repeated ID in ' . self::FILE);
            }
            $names[\strtolower($id)] = true;
        }

        return new self($data['uuid'], $data['id'], $data['aliases']);
    }

    /** @return array{uuid:string,id:string,aliases:list<string>} */
    public function toArray(): array
    {
        return ['uuid' => $this->uuid, 'id' => $this->id, 'aliases' => $this->aliases];
    }

    public function json(): string
    {
        return \json_encode($this->toArray(), \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT) . "\n";
    }
}
