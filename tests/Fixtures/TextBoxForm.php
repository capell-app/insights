<?php

declare(strict_types=1);

namespace Capell\Insights\Tests\Fixtures;

use Capell\Admin\Filament\Components\Forms\Editor\RichEditor as CapellRichEditor;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\RichEditor;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Livewire\Component;

/**
 * A form with a text box of Filament and one of Capell, which has a link box of its own.
 *
 * @property-read Schema $form
 */
final class TextBoxForm extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    /** @var array<string, mixed> */
    public array $data = [];

    public function mount(): void
    {
        $this->form->fill(['content' => '<p>Some words</p>', 'words' => '<p>Some words</p>']);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([RichEditor::make('content'), CapellRichEditor::make('words')]);
    }

    public function render(): string
    {
        return '<div>{{ $this->form }}<x-filament-actions::modals /></div>';
    }
}
