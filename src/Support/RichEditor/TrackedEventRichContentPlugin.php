<?php

declare(strict_types=1);

namespace Capell\Insights\Support\RichEditor;

use Capell\Insights\Enums\InsightsEventType;
use Capell\Insights\Providers\InsightsServiceProvider;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\Actions\LinkAction;
use Filament\Forms\Components\RichEditor\EditorCommand;
use Filament\Forms\Components\RichEditor\Plugins\Contracts\RichContentPlugin;
use Filament\Forms\Components\RichEditor\RichEditorTool;
use Filament\Forms\Components\TextInput;
use Filament\Forms\View\FormsIconAlias;
use Filament\Support\Facades\FilamentAsset;
use Filament\Support\Icons\Heroicon;
use Override;
use Tiptap\Core\Extension;

/**
 * Adds "Track as event" to the rich editor's link dialog. Filament replaces a tool and an action
 * by name, so this extends its own link tool and action with one field rather than adding a second
 * link control; the attribute itself is kept by TrackedEventLinkAttributes on both sides.
 */
final class TrackedEventRichContentPlugin implements RichContentPlugin
{
    public const string ASSET = 'tracked-event-link';

    /** @return array<Extension> */
    #[Override]
    public function getTipTapPhpExtensions(): array
    {
        return [new TrackedEventLinkAttributes];
    }

    /** @return array<string> */
    #[Override]
    public function getTipTapJsExtensions(): array
    {
        return [FilamentAsset::getScriptSrc(self::ASSET, InsightsServiceProvider::$name)];
    }

    /** @return array<RichEditorTool> */
    #[Override]
    public function getEditorTools(): array
    {
        return [
            RichEditorTool::make('link')
                ->label(__('filament-forms::components.rich_editor.tools.link'))
                ->action(arguments: '{ url: $getEditor().getAttributes(\'link\')?.href, shouldOpenInNewTab: $getEditor().getAttributes(\'link\')?.target === \'_blank\', insightsEvent: $getEditor().getAttributes(\'link\')?.insightsEvent ?? null }')
                ->toggle()
                ->icon(Heroicon::Link)
                ->iconAlias(FormsIconAlias::COMPONENTS_RICH_EDITOR_TOOLBAR_LINK),
        ];
    }

    /** @return array<Action> */
    #[Override]
    public function getEditorActions(): array
    {
        return [
            LinkAction::make()
                ->fillForm(fn (array $arguments): array => [
                    'url' => $arguments['url'] ?? null,
                    'shouldOpenInNewTab' => $arguments['shouldOpenInNewTab'] ?? false,
                    'insightsEvent' => $arguments['insightsEvent'] ?? null,
                ])
                ->schema([
                    TextInput::make('url')
                        ->label(__('filament-forms::components.rich_editor.actions.link.modal.form.url.label'))
                        ->inputMode('url'),
                    Checkbox::make('shouldOpenInNewTab')
                        ->label(__('filament-forms::components.rich_editor.actions.link.modal.form.should_open_in_new_tab.label')),
                    TextInput::make('insightsEvent')
                        ->label(__('capell-insights::settings.tracked_event.label'))
                        ->helperText(__('capell-insights::settings.tracked_event.helper'))
                        ->regex(InsightsEventType::TRACKED_EVENT_NAME_PATTERN)
                        ->maxLength(64),
                ])
                ->action(function (array $arguments, array $data, RichEditor $component): void {
                    $selection = $arguments['editorSelection'] ?? null;
                    $extendRange = ($selection['head'] ?? null) === ($selection['anchor'] ?? null)
                        ? [EditorCommand::make('extendMarkRange', arguments: ['link'])]
                        : [];

                    if (blank($data['url'] ?? null)) {
                        $component->runCommands([...$extendRange, EditorCommand::make('unsetLink')], editorSelection: $selection);

                        return;
                    }

                    $component->runCommands([...$extendRange, EditorCommand::make('setLink', arguments: [[
                        'href' => $data['url'],
                        'target' => ($data['shouldOpenInNewTab'] ?? false) ? '_blank' : null,
                        'insightsEvent' => TrackedEventLinkAttributes::valid($data['insightsEvent'] ?? null),
                    ]])], editorSelection: $selection);
                }),
        ];
    }
}
