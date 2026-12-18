<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Services\Ml\MlAnalyzer;
use App\Services\Ml\MlClient;
use App\Services\Ml\MlTasks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings > Intelligence: the optional ML service (docs/ml.md). Its
 * state, the tasks the owner switches on (search by content, text in
 * pictures, faces), pause, and the progress of each task with a way to
 * analyse everything again.
 */
class IntelligenceController extends Controller
{
    /** GET /settings/intelligence */
    public function index(MlClient $client, MlAnalyzer $analyzer): Response
    {
        $userId = (int) Auth::id();
        $status = $client->status();
        $serviceTasks = collect((array) ($status['info']['tasks'] ?? []))->keyBy('key');
        $enabled = $analyzer->enabledTasks($userId);
        $allowed = MlTasks::allowed();
        $counts = $analyzer->counts($userId);
        $settings = $analyzer->settings($userId);
        // Where the service runs and how the server is laid out: admins
        // only. Members keep their own switches, pause and progress.
        $admin = Gate::allows('admin');

        return Inertia::render('settings/Intelligence', [
            'service' => [
                'state' => $status['state'],
                'version' => $status['info']['version'] ?? null,
                'host' => $admin ? (parse_url((string) config('tidebox.ml.url'), PHP_URL_HOST) ?: null) : null,
            ],
            'admin' => $admin,
            'paused' => (bool) $settings->paused,
            'photos' => (clone $analyzer->photos($userId))->count(),
            'tasks' => array_map(fn (string $task): array => [
                'key' => $task,
                'allowed' => in_array($task, $allowed, true),
                'enabled' => in_array($task, $enabled, true),
                // available, missing_models, not_built; null when the service did not answer
                'service' => $serviceTasks[$task]['state'] ?? null,
                'phase' => $serviceTasks[$task]['phase'] ?? null,
                'counts' => $counts[$task],
            ], MlTasks::ALL),
            // Photos analysed per hour, last 30 days (the chart; the page
            // reloads it with the counts while analysis runs).
            'history' => $analyzer->history($userId),
            // The setup commands, written for this server: real paths and
            // the login shell of the user Tidebox runs as; in the Docker
            // image, the install helper (./tidebox ml on) instead. Admins only.
            'setup' => $client->configured() || ! $admin ? null : [
                'docker' => (bool) config('tidebox.ml.docker'),
                'ml_path' => base_path('ml'),
                'env_path' => base_path('.env'),
                'shell' => self::shell(),
            ],
        ]);
    }

    /**
     * The shell to write the setup commands for: powershell on Windows,
     * else fish or sh (bash, zsh, dash...) from the login shell of the user
     * Tidebox runs as, $SHELL when that cannot be read.
     */
    private static function shell(): string
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return 'powershell';
        }

        $path = '';

        if (function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
            $entry = posix_getpwuid(posix_geteuid());
            $path = is_array($entry) ? (string) ($entry['shell'] ?? '') : '';
        }

        if ($path === '') {
            $path = (string) getenv('SHELL');
        }

        return basename($path) === 'fish' ? 'fish' : 'sh';
    }

    /** PATCH /settings/intelligence: tasks switched on, pause. */
    public function update(Request $request, MlAnalyzer $analyzer): RedirectResponse
    {
        $data = $request->validate([
            'tasks' => ['sometimes', 'array'],
            'tasks.*' => ['string', Rule::in(MlTasks::ALL)],
            'paused' => ['sometimes', 'boolean'],
        ]);

        $settings = $analyzer->settings((int) Auth::id());

        if (array_key_exists('tasks', $data)) {
            $settings->tasks = array_values(array_unique($data['tasks']));
        }

        if (array_key_exists('paused', $data)) {
            $settings->paused = (bool) $data['paused'];
        }

        $settings->save();

        return back();
    }

    /** POST /settings/intelligence/check: ask the service again now. */
    public function check(MlClient $client): RedirectResponse
    {
        Inertia::flash('mlCheck', $client->status(fresh: true)['state']);

        return back();
    }

    /** DELETE /settings/intelligence/{task}: analyse every photo again for a task. */
    public function reset(string $task, MlAnalyzer $analyzer): RedirectResponse
    {
        abort_unless(MlTasks::valid($task), 404);

        Inertia::flash('mlReset', ['task' => $task, 'count' => $analyzer->reset((int) Auth::id(), $task)]);

        return back();
    }
}
