<?php

namespace App\Http\Controllers;

use App\Novel;
use App\Services\DuplicateSeries;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

class CommandController extends Controller
{
    protected $destructiveCommands = [
        'normalize_labels',
        'fix_chapters',
        'clean_content',
        'chapter_cleaner',
    ];

    protected $rateLimitPrefix = 'command_execution';
    protected $maxAsyncPerMinute = 5;

    protected $commands = [
        'toc' => [
            'name' => 'Scrape Table of Contents',
            'description' => 'Scrape novel table of contents to get all chapters',
            'command' => 'novel:toc',
            'params' => ['novel_id'],
        ],
        'chapter' => [
            'name' => 'Download Chapters',
            'description' => 'Download chapter content for novels',
            'command' => 'novel:chapter',
            'params' => ['novel_id'],
        ],
        // Reader-only (not listed on the Commands page): fetch one pending
        // chapter on demand from the chapter view.
        'download_chapter' => [
            'name' => 'Download Single Chapter',
            'description' => 'Download content for a single chapter by id',
            'command' => 'novel:chapter',
            'params' => ['chapter_id'],
        ],
        'epub' => [
            'name' => 'Generate ePub',
            'description' => 'Generate ePub files from downloaded chapters',
            'command' => 'novel:epub',
            'params' => ['novel_id'],
        ],
        'send_to_kindle' => [
            'name' => 'Send to Kindle',
            'description' => 'Email the generated ePub to your Kindle address',
            'command' => 'novel:send-to-kindle',
            'params' => ['novel_id'],
        ],
        'metadata' => [
            'name' => 'Update Metadata',
            'description' => 'Update novel metadata from external sources',
            'command' => 'novel:metadata',
            'params' => ['novel_id'],
        ],
        'origin' => [
            'name' => 'Detect Origin',
            'description' => 'Mark novels as translated or original English (NovelUpdates, else inferred)',
            'command' => 'novel:origin',
            'params' => ['novel_id'],
        ],
        'normalize_labels' => [
            'name' => 'Normalize Chapter Labels',
            'description' => 'Normalize chapter labels to consistent format',
            'command' => 'novel:normalize_labels',
            'params' => ['novel_id', 'dry_run', 'renumber', 'dedupe'],
            // Rewrites labels/numbers — never sweep every novel from the UI.
            'requires_novel' => true,
        ],
        'fix_chapters' => [
            'name' => 'Fix Chapter Numbers',
            'description' => 'Resolve chapters with missing numbers by elimination against the novel sequence',
            'command' => 'novel:fix_chapters',
            'params' => ['novel_id', 'dry_run'],
        ],
        'info' => [
            'name' => 'Show Novel Info',
            'description' => 'Display novel information and completion status',
            'command' => 'novel:info',
            'params' => [],
        ],
        'clean_content' => [
            'name' => 'Clean Formatting',
            'description' => 'Strip leftover CSS and ad-widget text from downloaded chapters',
            'command' => 'novel:clean_chapter_content',
            'params' => ['novel_id', 'dry_run'],
            'requires_novel' => true,
        ],
        'chapter_cleaner' => [
            'name' => 'Fix Empty Chapters',
            'description' => 'Re-download chapters that saved with little or no content',
            'command' => 'novel:chaptercleaner',
            'params' => ['novel_id', 'dry_run'],
            'requires_novel' => true,
        ],
        'create_novel' => [
            'name' => 'Create Novel',
            'description' => 'Create a new novel from URL',
            'command' => 'novel:create',
            // force: add even when a series of the same title is in the library.
            'params' => ['name', 'url', 'force'],
        ],
        'queue_health' => [
            'name' => 'Queue Health Check',
            'description' => 'Check the health of the queue system',
            'command' => 'queue:health-check',
            'params' => [],
        ],
        // Health → Storage "Measure now" (not listed on the Commands page).
        'storage_measure' => [
            'name' => 'Measure Storage',
            'description' => 'Measure storage used by novels, manga, backups, logs and the database',
            'command' => 'storage:measure',
            'params' => [],
        ],
        // Health → Storage "Clean up" (not listed on the Commands page): then measures again.
        'storage_prune' => [
            'name' => 'Clean Up Storage Leftovers',
            'description' => 'Remove manga folders of series or chapters no longer in the library, and unfinished downloads older than a day',
            'command' => 'storage:prune-leftovers',
            'params' => [],
        ],
    ];

    public function index()
    {
        return view('commands.index', [
            'commands' => $this->commands,
        ]);
    }

    public function showForm(string $command)
    {
        if (!isset($this->commands[$command])) {
            return redirect()->route('commands.index');
        }

        return view('commands.form', [
            'command' => $command,
            'config' => $this->commands[$command],
            'novels' => Novel::orderBy('name')->get(['id', 'name']),
            'isDestructive' => in_array($command, $this->destructiveCommands),
        ]);
    }

    public function execute(Request $request)
    {
        $command = $request->input('command');

        if (!isset($this->commands[$command])) {
            return response()->json(['success' => false, 'message' => 'Command not found'], 404);
        }

        $commandConfig = $this->commands[$command];

        if ($error = $this->missingNovelError($commandConfig, $request->input('novel_id'))) {
            return $error;
        }

        if ($error = $this->duplicateSeriesError($commandConfig, $request)) {
            return $error;
        }

        $artisanCommand = $commandConfig['command'];
        $params = $this->buildParams($request, $commandConfig);

        Log::info("Executing command: {$artisanCommand}", [
            'user' => 'local',
            'params' => $params,
        ]);

        try {
            $exitCode = Artisan::call($artisanCommand, $params);
            $output = Artisan::output();

            return response()->json([
                'success' => $exitCode === 0,
                'exit_code' => $exitCode,
                'output' => $output,
                'message' => $exitCode === 0 ? 'Command executed successfully' : 'Command failed',
            ]);
        } catch (\Exception $e) {
            Log::error("Command failed: {$artisanCommand}", ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage(),
                'output' => '',
            ], 500);
        }
    }

    public function executeAsync(Request $request)
    {
        $command = $request->input('command');

        if (!isset($this->commands[$command])) {
            return response()->json(['success' => false, 'message' => 'Command not found'], 404);
        }

        if ($error = $this->missingNovelError($this->commands[$command], $request->input('novel_id'))) {
            return $error;
        }

        // Before the rate limit: a refused duplicate queues nothing.
        if ($error = $this->duplicateSeriesError($this->commands[$command], $request)) {
            return $error;
        }

        $userId = 'local';
        $rateLimitKey = "{$this->rateLimitPrefix}:{$userId}";

        if (RateLimiter::tooManyAttempts($rateLimitKey, $this->maxAsyncPerMinute)) {
            $seconds = RateLimiter::availableIn($rateLimitKey);
            return response()->json([
                'success' => false,
                'message' => "Too many commands queued. Please wait {$seconds} seconds.",
            ], 429);
        }

        RateLimiter::hit($rateLimitKey, 60);

        $commandConfig = $this->commands[$command];
        $artisanCommand = $commandConfig['command'];
        $requestData = $request->all();
        $jobId = uniqid('cmd_', true);

        $params = [];
        if (in_array('novel_id', $commandConfig['params'])) {
            $params['novel'] = (int) ($requestData['novel_id'] ?? 0);
        }
        if (in_array('chapter_id', $commandConfig['params'])) {
            // Without the id the command would fall through to a full sweep.
            if (empty($requestData['chapter_id'])) {
                return response()->json(['success' => false, 'message' => 'chapter_id is required'], 422);
            }
            $params['--chapter'] = (int) $requestData['chapter_id'];
        }
        if (in_array('name', $commandConfig['params']) && !empty($requestData['name'])) {
            $params['name'] = $requestData['name'];
        }
        if (in_array('url', $commandConfig['params']) && !empty($requestData['url'])) {
            $params['url'] = $requestData['url'];
        }
        if (in_array('dry_run', $commandConfig['params']) && $request->boolean('dry_run')) {
            $params['--dry-run'] = true;
        }
        if (in_array('renumber', $commandConfig['params']) && $request->boolean('renumber')) {
            $params['--renumber'] = true;
        }
        if (in_array('dedupe', $commandConfig['params']) && $request->boolean('dedupe')) {
            $params['--dedupe'] = true;
        }
        if (in_array('force', $commandConfig['params']) && $request->boolean('force')) {
            $params['--force'] = true;
        }

        Log::info("Queuing async command: {$artisanCommand}", ['job_id' => $jobId, 'params' => $params]);

        \App\Jobs\RunNovelCommand::dispatch($artisanCommand, $params, $jobId)
            ->onQueue(\App\Jobs\RunNovelCommand::queueFor($artisanCommand, $params));

        return response()->json([
            'success' => true,
            'job_id' => $jobId,
            'message' => 'Command queued for execution',
        ]);
    }

    public function status(string $jobId)
    {
        $result = cache()->get("command_result_{$jobId}");

        if ($result === null) {
            return response()->json(['status' => 'running', 'message' => 'Command is still running']);
        }

        return response()->json(['status' => 'completed', 'result' => $result]);
    }

    protected function buildParams(Request $request, array $commandConfig): array
    {
        $params = [];

        if (in_array('novel_id', $commandConfig['params'])) {
            $params['novel'] = (int) $request->input('novel_id', 0);
        }
        if (in_array('chapter_id', $commandConfig['params'])) {
            $params['--chapter'] = (int) $request->input('chapter_id', 0);
        }
        if (in_array('name', $commandConfig['params'])) {
            $params['name'] = $request->input('name', '');
        }
        if (in_array('url', $commandConfig['params'])) {
            $params['url'] = $request->input('url', '');
        }
        if (in_array('dry_run', $commandConfig['params']) && $request->boolean('dry_run')) {
            $params['--dry-run'] = true;
        }
        if (in_array('renumber', $commandConfig['params']) && $request->boolean('renumber')) {
            $params['--renumber'] = true;
        }
        if (in_array('dedupe', $commandConfig['params']) && $request->boolean('dedupe')) {
            $params['--dedupe'] = true;
        }
        if (in_array('force', $commandConfig['params']) && $request->boolean('force')) {
            $params['--force'] = true;
        }

        return $params;
    }

    /**
     * novel:create refuses a series already in the library (DuplicateSeries)
     * before anything runs or is queued: 409 naming the existing series,
     * with `duplicate` {id, title, source, url, match}. A title match
     * ("title") may be added anyway with force=1; the same source page
     * ("source") never is.
     */
    protected function duplicateSeriesError(array $commandConfig, Request $request): ?\Illuminate\Http\JsonResponse
    {
        if ($commandConfig['command'] !== 'novel:create') {
            return null;
        }

        $name = trim((string) $request->input('name', ''));
        $url = trim((string) $request->input('url', ''));
        if ($name === '') {
            return null;
        }

        $existing = app(DuplicateSeries::class)->find($name, DuplicateSeries::mediumFor($url), [], $url);
        if ($existing === null || ($existing['by'] === DuplicateSeries::BY_TITLE && $request->boolean('force'))) {
            return null;
        }

        $novel = $existing['novel'];
        Log::info('Refused to add a series already in the library', ['name' => $name, 'url' => $url, 'existing' => $novel->id, 'by' => $existing['by']]);

        return response()->json([
            'success' => false,
            'message' => DuplicateSeries::message($novel),
            'duplicate' => DuplicateSeries::describe($novel) + [
                'url' => route('novels.show', $novel->id),
                'match' => $existing['by'],
            ],
        ], 409);
    }

    /**
     * Commands flagged requires_novel must target one novel: id 0 means
     * "all novels" to the artisan command, which the UI must never trigger.
     */
    protected function missingNovelError(array $commandConfig, $novelId): ?\Illuminate\Http\JsonResponse
    {
        if (!empty($commandConfig['requires_novel']) && (int) $novelId <= 0) {
            return response()->json([
                'success' => false,
                'message' => 'Pick a specific novel — this command cannot run against all novels.',
            ], 422);
        }

        return null;
    }
}
