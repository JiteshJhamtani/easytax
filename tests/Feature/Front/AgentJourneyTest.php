<?php

use App\Models\Application;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\Process\Process;

it('submits populated forms through the browser and checks the paid cases and reviewer downloads', function (): void {
    $dir = getenv('JOURNEY_DIR');
    expect(realpath($dir))->toBe($dir)->and($dir)->toMatch('#^/tmp/et-person\.[a-zA-Z0-9]+$#D')
        ->and(config('database.connections.mysql.unix_socket'))->toBe($dir.'/db.sock')
        ->and(config('database.connections.mysql.database'))->toBe('et_price_test');
    $catalogue = (bool) getenv('JOURNEY_CATALOGUE');
    File::ensureDirectoryExists($dir.'/client', 0700);
    foreach ($catalogue ? [] : ['jquery.dataTables.min.js', 'dataTables.bootstrap4.min.js', 'dataTables.bootstrap4.min.css'] as $asset) {
        expect(is_readable($dir.'/client/'.$asset))->toBeTrue('Cache DataTables 1.13.7 in the isolated client directory before running the offline browser.');
    }
    File::ensureDirectoryExists($dir.'/sessions', 0700);
    $run = strtolower(Str::random(10));
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $host = stream_socket_get_name($socket, false);
    fclose($socket);
    $env = ['APP_ENV' => 'testing', 'JOURNEY_CASES' => getenv('JOURNEY_CASES') ?: 'all', 'APP_URL' => 'http://'.$host, 'JOURNEY_RUN' => $run, 'JOURNEY_TOKEN' => Str::random(40),
        'JOURNEY_SECRET' => Str::random(26), 'APP_KEY' => 'base64:'.base64_encode(random_bytes(32))];
    if ($catalogue) {
        $env['JOURNEY_FORMS'] = json_encode(collect(config('service_previews'))->map(function (array $definition, string $slug): array {
            if ($definition['review']) {
                return ['review' => true];
            }

            return ['review' => false, 'answers' => ($definition['requires'] ?? []) + [
                $definition['driver'] => array_key_first($definition['fees'] ?? []) ?? ($slug === 'food-licence' ? 100000 : 10),
            ]];
        }), JSON_THROW_ON_ERROR);
    }
    $server = __DIR__.'/journey-server.php';
    $seed = new Process([PHP_BINARY, $server], base_path(), $env);
    $seed->mustRun();
    $ids = json_decode($seed->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    $env['JOURNEY_OPERATOR'] = (string) $ids['TEAM'];
    $book = new Spreadsheet;
    $book->getActiveSheet()->fromArray([
        ['SAMPLE ONLY - Kesar Looms Jaipur', 'FY 2025-26'], ['Invoice', 'Date', 'Net INR', 'GST INR'],
        ['QA-143', '2025-06-11', 24000, 4320], ['QA-171', '2025-06-25', 18000, 3240],
        ['Total', '', 42000, 7560],
    ]);
    (new Xlsx($book))->save($dir.'/client/invoices.xlsx');
    $photo = imagecreatetruecolor(360, 460);
    imagefill($photo, 0, 0, imagecolorallocate($photo, 226, 235, 236));
    $ink = imagecolorallocate($photo, 38, 79, 98);
    imagefilledellipse($photo, 180, 158, 146, 176, $ink);
    imagefilledellipse($photo, 180, 388, 300, 266, $ink);
    imagestring($photo, 5, 54, 24, 'SAMPLE ONLY - TEST SUBJECT', $ink);
    imagejpeg($photo, $dir.'/client/sample.jpg', 93);
    imagepng($photo, $dir.'/client/sample.png');
    $limits = getenv('JOURNEY_LOW_LIMITS')
        ? ['upload_max_filesize' => '128K', 'post_max_size' => '192K', 'max_file_uploads' => '1']
        : ['upload_max_filesize' => '20M', 'post_max_size' => '8M', 'max_file_uploads' => '20'];
    $limits += ['memory_limit' => '128M', 'max_execution_time' => '30', 'max_input_time' => '60', 'max_input_vars' => '1000'];
    $command = [PHP_BINARY];
    foreach ($limits as $setting => $value) {
        array_push($command, '-d', $setting.'='.$value);
    }
    $web = new Process([...$command, '-S', $host, '-t', public_path(), $server], base_path(), $env + ['JOURNEY_LIMITS' => json_encode($limits, JSON_THROW_ON_ERROR)]);
    $web->disableOutput()->setTimeout(null)->start();
    try {
        $browser = new Process(['node', __DIR__.'/agent-journey.cjs'], base_path(), $env);
        $browser->setTimeout(420)->run(function (string $type, string $line) use ($dir): void {
            if ($type === Process::ERR) {
                file_put_contents($dir.(getenv('JOURNEY_PACE') ? '/pace.log' : '/steps.log'), $line, FILE_APPEND);
            }
        });
        expect($browser->isSuccessful())->toBeTrue(substr($browser->getErrorOutput(), -2400));
        $results = json_decode($browser->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        expect($results)->not->toBeEmpty();
        if ($catalogue) {
            $submitted = Application::whereIn('agent_id', [$ids['AGENT'], $ids['AGENT2'], $ids['AGENT3'], $ids['AGENT4']])
                ->with(['service', 'media'])->get();
            $applications = $submitted->keyBy('service.slug');
            expect($submitted)->toHaveCount(count($results))->and($applications)->toHaveCount(count($results));
            if ($env['JOURNEY_CASES'] === 'all') {
                expect($results)->toHaveCount(48)
                    ->and(collect($results)->where('review', true))->toHaveCount(16);
            }
            foreach ($results as $row) {
                $case = $applications->get($row['slug']);
                expect($case)->not->toBeNull($row['slug'])
                    ->and($case->media->count())->toBe($row['files'], $row['slug'])
                    ->and((int) $case->expected_amount_paise)->toBe($row['paise'])
                    ->and($case->payment_status->value)->toBe($row['review'] ? 'PENDING' : 'PAID');
                if ($row['review']) {
                    $this->assertDatabaseHas('specialist_reviews', ['application_id' => $case->id, 'status' => 'requested']);
                }
                foreach ($row['values'] as $field => $value) {
                    expect((string) ($case->form_data[$field] ?? ''))->toBe($value, $row['slug'].' '.$field);
                }
            }

            return;
        }
        $applications = Application::where('agent_id', $ids['AGENT'])->with('service')->get()->keyBy('id');
        expect($applications)->toHaveCount(count($results));
        foreach ($results as $row) {
            $case = $applications->get($row['id']);
            expect($case)->not->toBeNull()->and($case->service->slug)->toBe($row['slug'])
                ->and($case->status->value)->toBe('COMPLETED')
                ->and($case->payment_status->value)->toBe('PAID')
                ->and((int) $case->expected_amount_paise)->toBe($row['paise'])
                ->and((int) $case->assigned_to)->toBe($ids['TEAM']);
            foreach ($row['expected'] as $field => $value) {
                expect((string) ($case->form_data[$field] ?? ''))->toBe((string) $value, $row['slug'].' '.$field);
            }
            $archive = new ZipArchive;
            expect($archive->open($dir.'/client/'.$row['id'].'.zip'))->toBeTrue();
            $hashes = [];
            for ($i = 0; $i < $archive->numFiles; $i++) {
                $hashes[] = hash('sha256', $archive->getFromIndex($i));
            }
            expect($archive->getFromIndex(0))->toStartWith('%PDF');
            $archive->close();
            array_shift($hashes);
            sort($hashes);
            sort($row['hashes']);
            expect($hashes)->toEqual($row['hashes'], $row['slug'].' proof contents');
        }
    } finally {
        $web->stop();
    }
})->skip(! getenv('JOURNEY_DIR') || ! getenv('AGENT_BROWSER_PATH'), 'Requires an isolated MySQL snapshot, private test directory and local Chromium.');
