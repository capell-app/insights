<?php

declare(strict_types=1);

use Capell\Insights\Support\TrackedEvent;
use Filament\Actions\Action;
use Illuminate\Support\Facades\Blade;

it('renders a tracked event name and location from the Blade directive, escaped', function (): void {
    $html = Blade::render('<a href="/demo" @insightsEvent(\'open_demo\', \'home "hero"\')>Try the demo</a>');

    expect($html)->toBe('<a href="/demo" data-capell-insights-event="open_demo" data-capell-insights-location="home &quot;hero&quot;">Try the demo</a>');
});

it('marks a Filament action as a tracked event without dropping its other attributes', function (): void {
    $action = Action::make('demo')
        ->extraAttributes(['class' => 'cta'])
        ->extraAttributes(TrackedEvent::attributes('open_demo', 'home.hero'), merge: true);

    expect($action->getExtraAttributes())
        ->toHaveCount(3)
        ->toHaveKey('class', 'cta')
        ->toHaveKey('data-capell-insights-event', 'open_demo')
        ->toHaveKey('data-capell-insights-location', 'home.hero');
});

it('refuses a tracked event name the tracker would drop', function (string $name): void {
    expect(fn (): array => TrackedEvent::attributes($name))->toThrow(InvalidArgumentException::class);
})->with(['upper case' => ['Open_Demo'], 'hyphen' => ['open-demo'], 'too long' => [str_repeat('a', 65)], 'empty' => ['']]);
