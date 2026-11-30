<?php

declare(strict_types=1);

namespace App\Engine\Workflow;

use App\Engine\Http\HttpException;

final class StaleWrite extends HttpException
{
    public function __construct()
    {
        parent::__construct(409, 'The record changed or was removed. Reload it and try again.');
    }
}
