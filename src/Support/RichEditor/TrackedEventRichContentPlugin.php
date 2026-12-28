<?php

declare(strict_types=1);

namespace Capell\Insights\Support\RichEditor;

use Capell\Admin\Filament\Components\Forms\Editor\LinkBox;
use Capell\Insights\Enums\InsightsEventType;
use Capell\Insights\Providers\InsightsServiceProvider;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\EditorCommand;
use Filament\Forms\Components\RichEditor\Plugins\Contracts\RichContentPlugin;
use Filament\Forms\Components\RichEditor\RichEditorTool;
use Filament\Forms\Components\TextInput;
use Filament\Forms\View\FormsIconAlias;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Filament\Support\Facades\FilamentAsset;
use Filament\Support\Icons\Heroicon;
use Override;
use Tiptap\Core\Extension;

/**
 * Adds "Track as event" to the text box's link box. Filament replaces a tool by name, so the link button opens
 * this box: Core's link box with one more field. The attribute itself is kept by TrackedEventLinkAttributes on both sides.
 */
final class TrackedEventRichContentPlugin implements RichContentPlugin
{
    public const string ASSET = 'tracked-event-link';

    /** A name of its own: Capell's text box puts its link box in place of every action called "link". */
    public const string LINK_BOX = 'trackedEventLink';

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
                ->action(self::LINK_BOX, arguments: '{ url: $getEditor().getAttributes(\'link\')?.href, shouldOpenInNewTab: $getEditor().getAttributes(\'link\')?.target === \'_blank\', insightsEvent: $getEditor().getAttributes(\'link\')?.insightsEvent ?? null }')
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
            LinkBox::make()
                ->name(self::LINK_BOX)
                ->fillForm(fn (array $arguments): array => [
                    'url' => $arguments['url'] ?? null,
                    'shouldOpenInNewTab' => $arguments['shouldOpenInNewTab'] ?? false,
                    'insightsEvent' => $arguments['insightsEvent'] ?? null,
                ])
                ->schema(static fn (Action $action, Schema $schema): array => [
                    ...self::linkBoxFields($action, $schema),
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

    /**
     * The fields Core's own link box shows for this text box, so an address is checked here as it is everywhere else.
     *
     * @return array<Component|Action|ActionGroup>
     */
    private static function linkBoxFields(Action $action, Schema $schema): array
    {
        return LinkBox::make()
            ->schemaComponent($action->getSchemaComponent())
            ->arguments($action->getArguments())
            ->getSchema($schema)
            ?->getComponents(withActions: true, withHidden: true) ?? [];
    }
}
