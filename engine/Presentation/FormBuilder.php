<?php

declare(strict_types=1);

namespace App\Engine\Presentation;

use App\Engine\Http\Request;
use App\Engine\Routing\Router;
use App\Engine\Schema\Schema;
use App\Engine\Security\Csrf;
use App\Engine\Template\TemplateManager;

final class FormBuilder
{
    public function __construct(
        private readonly Csrf $csrf,
        private readonly ?Request $request = null,
        private readonly ?TemplateManager $templates = null,
        private readonly ?Router $router = null,
    ) {}

    public function create(string $name, ?Request $request = null): Form
    {
        return new Form($name, $request ?? $this->request, $this->csrf, $this->templates, $this->router);
    }

    public function fromSchema(Schema $schema, ?Request $request = null): Form
    {
        $form = $this->create($schema->name(), $request);
        foreach ($schema->fields() as $field) {
            $form->field($field);
        }

        return $form;
    }

    /** @param array<string,mixed> $values
     *  @param array<string,string|int|float> $parameters
     */
    public function render(Schema $schema, Request $request, string $action, array $values = [], bool $validate = false, array $parameters = []): string
    {
        return $this->fromSchema($schema, $request)->action($action, $parameters)->fill($values)->render($validate);
    }
}
