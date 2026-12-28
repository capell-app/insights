<?php

declare(strict_types=1);

use Capell\Core\Contracts\Security\SanitizesPublicHtml;
use Capell\Core\Enums\HtmlSanitizerProfile;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Insights\Support\RichEditor\TrackedEventRichContentPlugin;
use Capell\Insights\Tests\Fixtures\TextBoxForm;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\RichContentRenderer;
use Illuminate\Support\Arr;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

/**
 * The link box of a text box, opened with its link button on the words the person selected.
 *
 * @param  array<string, mixed>  $link  the link that is there already
 */
function openLinkBox(array $link = [], string $textBox = 'words'): Testable
{
    $form = Livewire::test(TextBoxForm::class);
    $page = $form->instance();
    $editor = $page instanceof TextBoxForm ? $page->form->getComponent($textBox) : null;
    $button = $editor instanceof RichEditor ? (string) $editor->getTools()['link']->getJsHandler() : '';

    return $form->mountAction(TestAction::make(str($button)->betweenFirst("mountToolAction('", "'")->toString())->schemaComponent($textBox)->arguments([
        'editorSelection' => ['type' => 'text', 'anchor' => 1, 'head' => 5],
        ...$link,
    ]));
}

/**
 * What the box tells the text box to put on the words.
 *
 * @return array<string, mixed>
 */
function linkPutOnWords(Testable $box): array
{
    $events = (array) ($box->effects['dispatches'] ?? []);
    $event = Arr::first($events, static fn (mixed $event): bool => data_get($event, 'name') === 'run-rich-editor-commands');
    $command = Arr::first((array) data_get($event, 'params.commands'), static fn (mixed $command): bool => data_get($command, 'name') === 'setLink');

    return Arr::mapWithKeys((array) data_get($command, 'arguments.0'), static fn (mixed $value, int|string $name): array => [(string) $name => $value]);
}

it('keeps a valid tracked event name on a link through the editor round trip and drops an invalid one', function (): void {
    $render = fn (string $name): string => RichContentRenderer::make('<p><a href="https://example.test/demo" data-capell-insights-event="' . $name . '">Try the demo</a></p>')
        ->plugins([new TrackedEventRichContentPlugin])
        // Capell sanitises public rich text with Core's sanitiser (below), not Filament's.
        ->toUnsafeHtml();

    expect($render('open_demo'))->toContain('data-capell-insights-event="open_demo"')
        ->and($render('Open Demo'))->not->toContain('data-capell-insights-event');
});

it('gives every rich editor the tracked event link field', function (): void {
    $editor = RichEditor::make('content');
    $plugins = (fn (): array => $this->plugins)->call($editor);

    expect(collect($plugins)->contains(fn (object $plugin): bool => $plugin instanceof TrackedEventRichContentPlugin))->toBeTrue();
});

it('offers the event in the link box of every text box', function (string $textBox): void {
    $this->actingAsAdmin();
    $box = openLinkBox(textBox: $textBox)
        ->assertMountedActionModalSee('Track as event')
        ->fillForm(['url' => 'www.example.com', 'insightsEvent' => 'open_demo'])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect(linkPutOnWords($box))->toMatchArray(['href' => 'https://www.example.com', 'insightsEvent' => 'open_demo']);
})->with(['of Capell' => ['words'], 'of Filament' => ['content']]);

it('keeps the tracked event name when rich text is sanitised for the public page', function (): void {
    $html = resolve(SanitizesPublicHtml::class)->sanitize(
        '<p><a href="https://example.test/demo" data-capell-insights-event="open_demo" data-other="x">Try the demo</a></p>',
        HtmlSanitizerProfile::RichText,
    );

    expect($html)->toContain('data-capell-insights-event="open_demo"')
        ->and($html)->not->toContain('data-other');
});

it('finds a page of the site by its title, as the link box does without Insights', function (): void {
    $english = Language::factory()->english()->createOne(['default' => true]);
    $site = Site::factory()->language($english)->withTranslations(languages: $english, siteDomainData: ['default' => true, 'domain' => 'bakery.test', 'scheme' => 'https', 'path' => null])->createOne();
    $page = Page::factory()->site($site)->withTranslations(languages: $english, data: ['title' => 'Get in touch'], slug: '/contact')->createOne(['name' => 'Get in touch', 'visible_from' => now()->subDay()]);
    defer()->invoke();
    $this->actingAsAdmin();

    $box = openLinkBox()->assertMountedActionModalSee(__('capell-admin::link_box.page'))->fillForm(['page' => $page->getKey()]);
    $box->fillForm(['insightsEvent' => 'open_contact'])->callMountedAction()->assertHasNoFormErrors();

    expect(linkPutOnWords($box))->toMatchArray(['href' => '/contact', 'insightsEvent' => 'open_contact']);
});

it('makes a typed address work, or says why it cannot', function (string $typed, ?string $address): void {
    $this->actingAsAdmin();
    $box = openLinkBox()->fillForm(['url' => $typed])->callMountedAction();

    if ($address === null) {
        $box->assertHasFormErrors(['url']);
        expect(linkPutOnWords($box))->toBe([]);

        return;
    }

    $box->assertHasNoFormErrors();
    expect(linkPutOnWords($box)['href'] ?? null)->toBe($address);
})->with([
    'a website' => ['www.example.com', 'https://www.example.com'],
    'an email address' => ['shop@example.com', 'mailto:shop@example.com'],
    'a phone number' => ['020 7946 0958', 'tel:02079460958'],
    'a script' => ['javascript:alert(1)', null],
    'nothing by that name' => ['weddings', null],
]);

it('leaves the event of a link as it is when only the address changes', function (): void {
    $this->actingAsAdmin();
    $box = openLinkBox(['url' => 'https://example.com', 'shouldOpenInNewTab' => true, 'insightsEvent' => 'open_demo'])
        ->assertSchemaStateSet(['url' => 'https://example.com', 'insightsEvent' => 'open_demo'])
        ->fillForm(['url' => 'https://example.com/demo'])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect(linkPutOnWords($box))->toBe(['href' => 'https://example.com/demo', 'target' => '_blank', 'insightsEvent' => 'open_demo']);
});

it('refuses a name that is not an event name', function (): void {
    $this->actingAsAdmin();

    openLinkBox()->fillForm(['url' => 'https://example.com', 'insightsEvent' => 'Open Demo'])->callMountedAction()->assertHasFormErrors(['insightsEvent']);
});
