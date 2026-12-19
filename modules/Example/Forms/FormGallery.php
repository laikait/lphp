<?php

declare(strict_types=1);

namespace App\Modules\Example\Forms;

use App\Engine\Auth\Authorizer;
use App\Engine\Auth\Identity;
use App\Engine\Http\HttpException;
use App\Engine\Http\JsonResponse;
use App\Engine\Http\Request;
use App\Engine\Http\Response;
use App\Engine\Media\EditorAttachments;
use App\Engine\Media\EditorImages;
use App\Engine\Presentation\Form;
use App\Engine\Presentation\FormBuilder;
use App\Engine\Routing\Router;
use App\Engine\Schema\Field;
use App\Engine\Schema\Schema;
use App\Engine\Template\TemplateManager;

/** Example submissions are discarded. Local editor uploads are saved separately. */
final class FormGallery
{
    private const EXAMPLES = [
        'profile' => ['POST', 'Profile', 'Edit the sample profile. Use a pretend password for this demo.'],
        'choices' => ['PUT', 'Choices & groups', 'Open Shopping list to search for Fruit. With Dhaka selected, open Place and type “gul” to find Gulshan.'],
        'schedule' => ['PATCH', 'Dates & numbers', 'Choose an event date and start time. Turn on reminders to try the combined date and time picker.'],
        'uploads' => ['POST', 'File uploads', 'Drop up to four PNG or JPEG images here. Each file can be up to 2 MB.'],
        'editor' => ['POST', 'Tabs & editor', 'Type / to insert a block. Drag the six dots to move it or right-click for actions. Drafts save in this browser. Use sample content only.'],
        'wizard' => ['POST', 'Step-by-step form', 'Complete both steps, then submit everything together.'],
        'search' => ['GET', 'Schema search', 'Search the sample directory for a name like Dhanmondi. This form is generated from a schema.'],
        'confirm' => ['DELETE', 'Confirmation', 'Type REMOVE to simulate a delete request. This example never deletes data.'],
    ];

    private const PLACES = [
        'dhaka' => ['Dhaka' => ['dhanmondi' => 'Dhanmondi', 'gulshan' => 'Gulshan'], 'Narayanganj' => ['sonargaon' => 'Sonargaon']],
        'sylhet' => ['Sylhet' => ['zindabazar' => 'Zindabazar', 'ambarkhana' => 'Ambarkhana'], 'Moulvibazar' => ['sreemangal' => 'Sreemangal']],
    ];

    public function __invoke(
        Request $request,
        FormBuilder $forms,
        TemplateManager $templates,
        Identity $identity,
        Authorizer $access,
        Router $router,
    ): Response
    {
        $current = $request->isMethod('GET') ? $request->query('example') : $request->input('example');
        if ($current !== null || !$request->isMethod('GET')) {
            if (!\is_string($current) || !isset(self::EXAMPLES[$current]) || !$request->isMethod(self::EXAMPLES[$current][0])) {
                throw HttpException::badRequest('Unknown form or incorrect method.');
            }
        }

        $examples = [];
        $status = 200;
        $headers = ['Cache-Control' => 'private, no-store'];
        foreach (self::EXAMPLES as $id => [$method, $title, $description]) {
            $collaborate = $id === 'editor' && !$identity->isGuest() && $router->route('collaboration.read') !== null
                && $access->allows($identity, 'collaboration.view', 'demo:forms:story');
            $route = $method === 'GET' ? 'forms' : 'forms.' . \strtolower($method);
            $form = $this->example($forms, $request, $id, $collaborate)->action($router->url($route) . '#' . $id)
                ->method($method)->ajax()->hidden('example')->fill(['example' => $id]);
            $message = '';
            if ($current === $id) {
                if ($form->bind()->validate()->isValid()) {
                    $message = $this->feedback($id, $form, $method);
                    if ($request->isAjax()) {
                        return new JsonResponse(['message' => $message], headers: $headers);
                    }
                } else {
                    $status = 422;
                    if ($request->isAjax()) {
                        return (new Response($form->render(), 422, $headers))->withContentType('text/html');
                    }
                }
            }
            $examples[$id] = \compact('title', 'description', 'method', 'message') + ['html' => $form->render()];
        }

        $page = $templates->render('@Example/forms', ['examples' => $examples, 'home' => $router->url('home')]);
        return (new Response($page, $status, $headers))->withContentType('text/html');
    }

    public function attachments(Request $request, EditorAttachments $library): Response
    {
        return self::localEditor($request) ? $library($request) : new Response('Local demo only', 403);
    }

    public function images(Request $request, EditorImages $library): JsonResponse
    {
        if (!self::localEditor($request)) {
            return new JsonResponse(['message' => 'This demo library is local only.'], 403);
        }
        return $library($request);
    }

    private static function localEditor(Request $request): bool
    {
        $host = \strtolower($request->host());
        return $request->ipAddress()?->isLoopback() === true
            && (\in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)
                || \str_ends_with($host, '.localhost') || \str_ends_with($host, '.test'));
    }

    public function options(Request $request): JsonResponse
    {
        $region = $request->query('parent');
        $search = $request->query('search', '');
        if (!\is_string($region) || !isset(self::PLACES[$region]) || !\is_string($search)) {
            throw HttpException::badRequest('Choose a region and a search term.');
        }
        return new JsonResponse($this->matches($region, $search));
    }

    /** @return array<string,array<string,string>> */
    private function matches(string $region, string $term): array
    {
        $matches = [];
        foreach (self::PLACES[$region] as $group => $places) {
            foreach ($places as $id => $label) {
                if (\stripos($group . ' ' . $label, \trim($term)) !== false) {
                    $matches[$group][$id] = $label;
                }
            }
        }
        return $matches;
    }

    private function feedback(string $id, Form $form, string $method): string
    {
        if ($id === 'search') {
            $term = $form->validated()['keyword'] ?? '';
            $results = [];
            foreach (\array_keys(self::PLACES) as $region) {
                foreach ($this->matches($region, $term) as $places) {
                    $results = [...$results, ...\array_values($places)];
                }
            }
            return $results ? \implode(' · ', $results) : 'No matching places.';
        }
        if ($id === 'uploads') {
            $count = \count($form->uploads('photos'));
            return ($count === 1 ? '1 image' : $count . ' images') . ' validated. No files saved.';
        }
        return $method . ' validated. No changes saved.';
    }

    private function example(FormBuilder $forms, Request $request, string $id, bool $collaborate): Form
    {
        $form = $forms->create($id, $request);
        if ($id === 'editor') {
            $form->tab('Content')->richText('story', format: 'html')->toolbar('full')->seoMetadata()
                ->autosave(30)->wordCount()->readingTime()->templates()
                ->blockEditing()->outline()->devicePreview()->contextMenu()->height(380);
            if ($collaborate) {
                $form->collaboration('demo:forms:story');
            }
            if (self::localEditor($request)) {
                $form->imageLibrary('forms.images')->attachmentLibrary('forms.attachments');
            }
        }
        return match ($id) {
            'profile' => $form->grid(2)
                ->text('name')->label('Display name')->required()->length(2, 60)
                ->email('email')->label('Email address')->required()
                ->password('password')->label('Demo password')->placeholder('Optional, 8+ characters')->length(8, 64)
                ->text('reference')->label('Member ID · read only')->readonly()
                ->textarea('bio')->label('About you')->rows(3)->span(2)->length(null, 300)
                ->radio('contact')->label('Contact preference')->options(['email' => 'Email', 'phone' => 'Phone'])
                ->checkbox('news')->label('Send monthly updates')->checked()
                ->fill(['name' => 'Samira Rahman', 'email' => 'samira@example.com', 'reference' => 'LK-1048', 'contact' => 'email'])
                ->submit('Check profile'),
            'choices' => $form->grid(2)
                ->select('items')->label('Shopping list')->multiple(5)->searchable()->options([
                    'other' => 'Other',
                    'Fruit' => ['apple' => 'Apple', 'mango' => 'Mango', 'pear' => ['label' => 'Pear · sold out', 'disabled' => true]],
                    'Vegetables' => ['carrot' => 'Carrot', 'potato' => 'Potato'],
                    'Seasonal' => ['disabled' => true, 'options' => ['plum' => 'Plum']],
                ])->span(2)
                ->select('region')->label('Region')->options(['dhaka' => 'Dhaka', 'sylhet' => 'Sylhet'])->required()
                ->select('area')->label('Area · dependent')->dependsOn('region', self::PLACES)
                ->select('place')->label('Place · remote search')->placeholder('Select a place')->remote('forms.options', static function (string $place, string $region): bool {
                    foreach (self::PLACES[$region] ?? [] as $places) {
                        if (isset($places[$place])) {
                            return true;
                        }
                    }
                    return false;
                }, 'region')->span(2)
                ->fill(['region' => 'dhaka', 'items' => ['mango']])->submit('Check choices'),
            'schedule' => $form->grid(2)
                ->date('day')->label('Event date')->required()->time('time')->label('Start time')
                ->integer('seats')->label('Seats')->min(1)->max(50)
                ->number('price')->label('Price (BDT)')->min(0)
                ->color('accent')->label('Calendar color')->alpha()->format('hex')->text('zone')->label('Time zone · disabled')->disabled()
                ->toggle('remind')->label('Set a reminder')
                ->dateTime('reminder')->yearRange(backward: 5, forward: 10)->label('Remind me at')->visibleWhen('remind', 1)->required()
                ->fill(['time' => '10:30', 'seats' => 12, 'price' => 250, 'accent' => '#157568CC', 'zone' => 'Asia/Dhaka'])
                ->accordion('More color formats')
                ->color('solid')->label('HEX')->palette(['#157568', '#D97706', '#6366F1', '#C02655'])
                ->color('rgb')->format('rgb')->label('RGB')
                ->color('rgba')->format('rgba')->label('RGBA')
                ->color('hsl')->format('hsl')->label('HSL')
                ->color('hsla')->format('hsla')->label('HSLA')
                ->fill(['solid' => '#157568', 'rgb' => 'rgb(21, 117, 104)', 'rgba' => 'rgba(21, 117, 104, 0.8)', 'hsl' => 'hsl(172, 70%, 27%)', 'hsla' => 'hsla(172, 70%, 27%, 0.8)'])
                ->submit('Check schedule'),
            'uploads' => $form->file('photos')->label('Gallery images')->accept('image/png,image/jpeg')
                ->maxBytes(2097152)->multiple(4)->preview()->dropzone()->required()
                ->file('document')->label('Optional PDF · up to 2 MB')->accept('application/pdf')->maxBytes(2097152)
                ->submit('Validate files'),
            'editor' => $form
                ->label('Article')->rows(12)->required()
                ->tab('Summary')->textarea('summary')->rows(3)->length(null, 160)
                ->accordion('More settings')->text('author')->checkbox('comments')->label('Allow comments')
                ->fill(['story' => '<h2>A weekend in Sylhet</h2><p>Start the morning with a cup of <strong>seven-layer tea</strong> before heading out to the gardens.</p><blockquote><p>Leave time to explore the trails on foot.</p></blockquote><p>Pack a raincoat, a notebook and a pair of walking shoes.</p>', 'author' => 'Samira Rahman'])->submit('Check article'),
            'wizard' => $form->step('1. Your team')->text('team')->label('Team name')->required()
                ->step('2. Invitations')->email('guests')->label('Invitees')->placeholder('guest@example.com')->repeatable(5)
                ->submit('Check invitations'),
            'search' => $forms->fromSchema(Schema::of('search', Field::string('keyword')->optional()->length(null, 60)), $request)
                ->placeholder('Search places')->fieldTemplate('components/field')->template('components/form')->submit('Search'),
            'confirm' => $form->fieldset('Remove sample item')->field(Field::string('confirmation')->oneOf(['REMOVE']))
                ->label('Confirmation word')->placeholder('REMOVE')->submit('Simulate deletion'),
            default => throw HttpException::notFound(),
        };
    }
}
