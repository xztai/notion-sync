<?php

namespace Tests\Feature\Portal;

use App\Jobs\WorkerHeartbeat;
use App\Models\SyncRun;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class StatusTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->freezeSecond();
    }

    public function test_the_boot_probe_keeps_laravel_diagnostics_without_remote_assets(): void
    {
        Event::fake([DiagnosingHealth::class]);

        $this->get('/up')->assertOk()->assertExactJson(['status' => 'up']);
        Event::assertDispatched(DiagnosingHealth::class);
    }

    public function test_the_worker_is_stale_only_after_three_minutes_and_can_recover(): void
    {
        $this->get('/status')
            ->assertOk()
            ->assertSee('Ожидание первого сигнала')
            ->assertSee('Ожидание первой загрузки');

        (new WorkerHeartbeat)->handle();
        $this->travel(180)->seconds();
        $this->get('/status')->assertOk()->assertSee('Работает');

        $this->travel(1)->second();
        $this->get('/status')->assertServiceUnavailable()->assertSee('Нет сигнала больше трёх минут');

        (new WorkerHeartbeat)->handle();
        $this->get('/status')->assertOk()->assertSee('Работает');
    }

    public function test_last_success_survives_a_failure_without_exposing_private_details(): void
    {
        $start = CarbonImmutable::now('UTC');
        $notion = SyncRun::start('notion', 'delta', $start);
        $notion->finish();
        $this->travel(5)->minutes();
        SyncRun::start('notion', 'delta', $start->addMinutes(5))->finish('private-code');

        $github = SyncRun::start('github', 'guide', $start->addMinutes(5));
        $this->get('/status')->assertSee('Выполняется');
        $github->seen++;
        $github->updated++;
        $github->finish();

        DB::table('failed_jobs')->insert([
            'uuid' => Str::uuid(),
            'connection' => 'database',
            'queue' => 'default',
            'payload' => 'private-body',
            'exception' => 'private-error',
        ]);

        $this->get('/status')
            ->assertOk()
            ->assertViewHas('failed', 1)
            ->assertSeeInOrder([
                'Notion', 'Ошибка последнего запуска', $start->format('d.m.Y H:i:s').' UTC',
                'GitHub', 'Проверено 1, обновлено 1', $start->addMinutes(5)->format('d.m.Y H:i:s').' UTC',
            ])
            ->assertDontSee('private-');
    }

    public function test_database_outage_returns_a_short_safe_response_without_starting_a_session(): void
    {
        $default = DB::getDefaultConnection();
        config([
            'session.driver' => 'database',
            'database.connections.unavailable' => [
                'driver' => 'pgsql',
                'host' => '127.0.0.1',
                'port' => 1,
                'database' => 'unreachable_test',
                'username' => 'private-user',
                'password' => '',
            ],
        ]);

        DB::setDefaultConnection('unavailable');
        try {
            $this->get('/status')
                ->assertServiceUnavailable()
                ->assertSee('База данных недоступна')
                ->assertHeaderMissing('Set-Cookie')
                ->assertDontSee('private-user')
                ->assertDontSee('SQLSTATE')
                ->assertDontSee('unreachable_test');
            $this->get('/up')->assertOk();
        } finally {
            DB::setDefaultConnection($default);
        }
    }
}
