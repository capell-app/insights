<?php

declare(strict_types=1);

use Capell\Core\Contracts\Security\SanitizesPublicHtml;
use Capell\Core\Enums\HtmlSanitizerProfile;
use Capell\Insights\Support\RichEditor\TrackedEventRichContentPlugin;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\RichContentRenderer;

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

    expect(collect($plugins)->contains(fn (object $plugin): bool => $plugin instanceof TrackedEventRichContentPlugin))->toBeTrue()
        ->and(collect((new TrackedEventRichContentPlugin)->getEditorActions())->first()?->getName())->toBe('link');
});

it('keeps the tracked event name when rich text is sanitised for the public page', function (): void {
    $html = resolve(SanitizesPublicHtml::class)->sanitize(
        '<p><a href="https://example.test/demo" data-capell-insights-event="open_demo" data-other="x">Try the demo</a></p>',
        HtmlSanitizerProfile::RichText,
    );

    expect($html)->toContain('data-capell-insights-event="open_demo"')
        ->and($html)->not->toContain('data-other');
});
