<?php

declare(strict_types=1);

namespace Capell\Insights\Tests\Feature\Filament;

use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Admin\Providers\Filament\AdminPanelProvider;
use Capell\Admin\Testing\Filament\AdminListSweep;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Insights\Filament\Widgets\PagesListTrafficChart;
use Capell\Insights\Models\InsightsDailyRollup;
use Capell\Insights\Settings\InsightsSettings;
use Capell\Insights\Tests\InsightsTestCase;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Override;
use PHPUnit\Framework\Attributes\Test;

/** The chart on the real Pages list, which needs the admin panel the other tests here do without. */
final class PagesListWithTrafficChartTest extends InsightsTestCase
{
    use CreatesAdminUser;

    #[Test]
    public function the_list_keeps_working_and_the_chart_follows_it_when_both_are_sent_together(): void
    {
        $this->actingAsAdmin();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $quiet = Site::factory()->withTranslations()->createOne();
        $busy = Site::factory()->withTranslations()->createOne();
        $this->views($quiet, 4);
        $this->views($busy, 20);
        Page::factory()->site($quiet)->createOne();

        $this->show(true);
        $list = Livewire::withoutLazyLoading()->test(ListPages::class);
        $list->assertSeeLivewire(PagesListTrafficChart::class); // @phpstan-ignore method.notFound

        foreach ([
            [['tableSearch' => 'a'], []],
            [['tableSort' => 'name:asc'], []],
            [[], [['gotoPage', [2, 'page']]]],
            [[], [['removeTableFilters', []]]],
        ] as [$updates, $calls]) {
            AdminListSweep::sendAsBrowser($list, $updates, $calls)->assertOk();
        }

        $response = AdminListSweep::sendAsBrowser($list, ['activeTab' => (string) $busy->getKey()])->assertOk();
        /** @var list<array{name: string, params: array{data: array{datasets: list<array{data: list<int>}>}}}> $dispatched */
        $dispatched = array_values(array_filter((array) $response->json('components.*.effects.dispatches.*')));
        $charts = array_values(array_filter($dispatched, static fn (array $event): bool => $event['name'] === 'updateChartData'));

        $this->assertCount(1, $charts);
        $this->assertSame(20, array_sum($charts[0]['params']['data']['datasets'][0]['data']));
    }

    #[Test]
    public function the_chart_stays_away_until_it_is_switched_on(): void
    {
        $this->actingAsAdmin();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->views(Site::factory()->withTranslations()->createOne(), 4);

        DB::enableQueryLog();
        Livewire::withoutLazyLoading()->test(ListPages::class)->assertDontSeeLivewire(PagesListTrafficChart::class); // @phpstan-ignore method.notFound
        $asked = array_filter(DB::getQueryLog(), static fn (array $query): bool => str_contains($query['query'], (new InsightsDailyRollup)->getTable()));

        $this->assertSame([], $asked);
        $this->assertFalse((new InsightsSettings)->show_page_views_above_lists);
    }

    #[Override]
    protected function getPackageProviders(mixed $app): array
    {
        return [...parent::getPackageProviders($app), AdminPanelProvider::class];
    }

    private function show(bool $on): void
    {
        $settings = resolve(InsightsSettings::class);
        $settings->show_page_views_above_lists = $on;
        $settings->save();
    }

    private function views(Site $site, int $views): void
    {
        InsightsDailyRollup::query()->create([
            'day' => CarbonImmutable::today('UTC')->toDateString(),
            'site_id' => $site->getKey(),
            'site_scope_id' => $site->getKey(),
            'language_scope_id' => 0,
            'language_id' => null,
            'type' => 'page_view',
            'path' => '/',
            'page_views' => $views,
        ]);
    }
}
