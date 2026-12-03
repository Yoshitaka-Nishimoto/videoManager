<?php

namespace Tests\Feature;

use App\Jobs\PrepareRemotion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class PrepareRemotionTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_button_queues_the_preparation_once(): void
    {
        Queue::fake();
        $this->actingAs(User::factory()->create());

        Livewire::test('pages::productions.index')
            ->assertSee('まだ準備していません')
            ->call('prepare')
            ->assertSee('待っています')
            ->call('prepare');

        Queue::assertPushed(PrepareRemotion::class, 1);
        Queue::assertPushed(PrepareRemotion::class, fn (PrepareRemotion $job) => $job->connection === 'remotion');
    }

    public function test_the_job_runs_the_fixture_still_and_records_the_result(): void
    {
        Process::fake([
            '*' => Process::result(implode("\n", [
                '{"type":"stage","stage":"bundling","cached":true}',
                '{"type":"done","outputPath":"out/still-s1.png","sizeBytes":1,"renderMs":4200,"remotionVersion":"4.0.534"}',
            ])),
        ]);

        (new PrepareRemotion)->handle();

        Process::assertRan(fn ($process) => $process->command === [config('remotion.node_binary'), config('remotion.render_script'), PrepareRemotion::FIXTURE]
            && $process->path === config('remotion.project_path'));

        $state = PrepareRemotion::state();
        $this->assertSame(PrepareRemotion::STATUS_DONE, $state['status']);
        $this->assertSame(4200, $state['render_ms']);
        $this->assertTrue($state['bundle_cached']);

        $this->actingAs(User::factory()->create());
        Livewire::test('pages::productions.index')->assertSee('準備できました')->assertSee('4.2 秒');
    }

    public function test_a_failure_is_shown_with_the_message(): void
    {
        Process::fake(['*' => Process::result('{"type":"error","message":"Chrome を起動できません"}', exitCode: 1)]);
        $job = new PrepareRemotion;

        try {
            $job->handle();
            $this->fail('例外が出るはず');
        } catch (\RuntimeException $e) {
            $job->failed($e);
        }

        $this->assertSame(PrepareRemotion::STATUS_FAILED, PrepareRemotion::state()['status']);

        $this->actingAs(User::factory()->create());
        Livewire::test('pages::productions.index')->assertSee('Chrome を起動できません');
    }
}
