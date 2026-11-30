<?php

declare(strict_types=1);

namespace App\Modules\Accounts;

use App\Engine\Cli\Output;
use App\Engine\Http\HttpException;

final class RoleCommands
{
    public function __construct(private readonly AccountRoles $roles) {}

    public function set(string $role, string $file, Output $output): int
    {
        $json = \is_file($file) && \is_readable($file) ? \file_get_contents($file) : false;
        if ($json === false) {
            $output->error('Provide a readable JSON file for role access.');

            return 1;
        }

        try {
            $this->roles->save($role, $json);
        } catch (\DomainException $failure) {
            $output->error($failure->getMessage());

            return 1;
        }

        $output->line(\sprintf('Saved database role "%s".', $role));

        return 0;
    }

    public function listing(Output $output): int
    {
        $rows = [];
        foreach ($this->roles->listing() as $role => $capabilities) {
            $rows[] = [$role, \implode(', ', $capabilities) ?: '-'];
        }

        if ($rows === []) {
            $output->line('No database roles are defined.');
        } else {
            $output->table(['ROLE', 'CAPABILITIES'], $rows);
        }

        return 0;
    }

    public function grant(string $email, string $role, Output $output): int
    {
        try {
            $granted = $this->roles->grant($email, $role);
        } catch (\DomainException|HttpException $failure) {
            $output->error($failure->getMessage());

            return 1;
        }

        $output->line($granted ? 'Role granted.' : 'This account already has the database role.');

        return 0;
    }

    public function revoke(string $email, string $role, Output $output): int
    {
        try {
            $revoked = $this->roles->revoke($email, $role);
        } catch (\DomainException|HttpException $failure) {
            $output->error($failure->getMessage());

            return 1;
        }

        $output->line($revoked ? 'Role revoked.' : 'This account has no database assignment for the role.');

        return 0;
    }
}
