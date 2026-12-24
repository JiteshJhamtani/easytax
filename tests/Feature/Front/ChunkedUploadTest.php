<?php

use App\Models\Service;
use App\Models\User;
use App\Services\AgentFormDrafts;
use App\Services\DraftAttachments;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    Storage::fake('private');
    $this->agent = User::factory()->create(['role' => 'AGENT', 'is_active' => true]);
    $this->actingAs($this->agent);
    $this->slug = 'itr-filing';
    Service::firstOrCreate(['slug' => $this->slug], ['name' => 'ITR', 'active' => true, 'price' => 350]);
    $this->endpoint = route('services.draft.upload', $this->slug);
    $this->draft = (string) Str::uuid();
    $this->transfer = hash('sha256', Str::random());
    $this->pdf = "%PDF-1.4\n".str_repeat('A', 300000)."\n%%EOF";
    $this->attachments = app(DraftAttachments::class);
    $this->sendPart = function (int $offset = 0, array $replace = [], ?string $content = null) {
        $content ??= $this->pdf;

        return $this->postJson($this->endpoint, $replace + [
            'draft_id' => $this->draft, 'transfer' => $this->transfer, 'field' => 'pan', 'action' => 'upload',
            'index' => 0, 'count' => 1, 'filename' => 'client.pdf', 'offset' => $offset, 'size' => strlen($content), 'sha256' => hash('sha256', $content),
            'chunk' => UploadedFile::fake()->createWithContent('part.bin', substr($content, $offset, 200000)),
        ]);
    };
});

it('resumes only the next offset and commits a verified proof once even after retries', function (): void {
    $send = $this->sendPart;
    $send(200000)->assertConflict();
    $send()->assertOk()->assertJsonPath('offset', 200000);
    $send()->assertOk()->assertJsonPath('offset', 200000);
    expect($this->attachments->listing($this->agent->id, $this->slug, $this->draft))->toBeEmpty();
    $send(250000)->assertConflict();
    $send(200000, ['draft_id' => (string) Str::uuid()])->assertConflict();
    $other = User::factory()->create(['role' => 'AGENT', 'is_active' => true]);
    $this->actingAs($other);
    $send(200000)->assertConflict();
    $this->actingAs($this->agent);
    $revision = $send(200000)->assertOk()->json('revision');
    $send(200000)->assertOk()->assertJsonPath('revision', $revision);
    $files = $this->attachments->restore($this->agent->id, $this->slug, $this->draft, ['pan' => $revision]);
    expect($files['pan']->get())->toBe($this->pdf);
    $this->postJson($this->endpoint, ['draft_id' => $this->draft, 'action' => 'remove', 'field' => 'pan'])->assertOk();
    expect(fn () => $this->attachments->restore($this->agent->id, $this->slug, $this->draft, ['pan' => $revision]))->toThrow(ValidationException::class);
    app(AgentFormDrafts::class)->forget($this->agent->id, $this->slug, $this->draft);
    $send()->assertConflict();
});

it('rejects invalid metadata, sizes, slot limits, file content and incomplete transfers', function (): void {
    $send = $this->sendPart;
    foreach ([['field' => 'nonexistent'], ['count' => 2], ['filename' => 'bad.exe'], ['size' => 5242881], ['index' => 1], ['filename' => '../client.pdf'], ['chunk' => UploadedFile::fake()->create('big.bin', 1025)]] as $invalid) {
        $send(0, $invalid)->assertUnprocessable();
    }
    $send(0, [], 'a misleading PDF filename')->assertUnprocessable();
    $send(0, ['sha256' => str_repeat('0', 64)], '%PDF-1.4 sample')->assertUnprocessable();
    expect($this->attachments->listing($this->agent->id, $this->slug, $this->draft))->toBeEmpty();
    $send()->assertOk();
    $this->travel(8)->days();
    $this->attachments->purge();
    expect(Storage::disk('private')->allFiles())->toBeEmpty();
});

it('keeps the previous complete selection until all replacement files pass validation', function (): void {
    $send = $this->sendPart;
    $slot = ['field' => 'other_documents'];
    $old = $send(0, $slot, '%PDF-1.4 old')->assertOk()->json('revision');
    $batch = $slot + ['count' => 2, 'transfer' => hash('sha256', Str::random())];
    $send(0, $batch, '%PDF-1.4 first')->assertOk();
    $send(0, $batch + ['index' => 1], 'bad')->assertUnprocessable();
    expect($this->attachments->restore($this->agent->id, $this->slug, $this->draft, ['other_documents' => $old])['other_documents'][0]->get())->toBe('%PDF-1.4 old');
    $send(0, $batch, '%PDF-1.4 first')->assertOk();
    $new = $send(0, $batch + ['index' => 1], '%PDF-1.4 second')->assertOk()->json('revision');
    expect($this->attachments->restore($this->agent->id, $this->slug, $this->draft, ['other_documents' => $new])['other_documents'])->toHaveCount(2);
    expect(fn () => $this->attachments->restore($this->agent->id, $this->slug, $this->draft, ['other_documents' => $old]))->toThrow(ValidationException::class);
});

it('restores five MiB byte for byte with adaptive chunks after an interrupted draft', function (int $pieceSize): void {
    $drafts = app(AgentFormDrafts::class);
    $drafts->save($this->agent->id, $this->slug, $this->draft, ['first_name' => 'Nisha']);
    $pdf = str_pad("%PDF-1.4\n", 5242880 - 6, 'X')."\n%%EOF";
    $digest = hash('sha256', $pdf);
    for ($offset = 0; $offset < strlen($pdf); $offset += $pieceSize) {
        $part = [
            'draft_id' => $this->draft, 'transfer' => $this->transfer, 'field' => 'pan', 'action' => 'upload',
            'index' => 0, 'count' => 1, 'filename' => 'client.pdf', 'offset' => $offset, 'size' => strlen($pdf), 'sha256' => $digest,
            'chunk' => UploadedFile::fake()->createWithContent('part.bin', substr($pdf, $offset, $pieceSize)),
        ];
        $result = $this->postJson($this->endpoint, $part)->assertOk();
        if ($offset + $pieceSize < strlen($pdf)) {
            $result->assertJsonPath('offset', $offset + $pieceSize);
        }
        if ($offset === 2 * $pieceSize) {
            $this->travel(1)->hour();
            $part['offset'] = 0;
            $part['chunk'] = UploadedFile::fake()->createWithContent('part.bin', substr($pdf, 0, $pieceSize));
            $this->postJson($this->endpoint, $part)->assertOk()->assertJsonPath('offset', 3 * $pieceSize);
        }
    }

    $proof = $this->attachments->restore($this->agent->id, $this->slug, $this->draft, ['pan' => $result->json('revision')]);
    expect(hash_file('sha256', $proof['pan']->getPathname()))->toBe($digest)
        ->and($drafts->read($this->agent->id, $this->slug, $this->draft))->toBe(['first_name' => 'Nisha']);
})->with(['low limit' => 128 * 1024, 'production limit' => 1024 * 1024]);

it('rejects oversized files before staging chunks or direct draft uploads', function (): void {
    $docs = collect(config('service_forms.itr-filing.documents'))->map(fn (array $doc): array => ['max_mb' => 1] + $doc)->all();
    config(['service_forms.itr-filing.documents' => $docs]);
    ($this->sendPart)(0, ['size' => 1048577])->assertUnprocessable();
    expect(fn () => $this->attachments->update($this->agent->id, $this->slug, $this->draft, ['pan' => UploadedFile::fake()->create('example.pdf', 1025, 'application/pdf')], []))->toThrow(ValidationException::class);
    expect(Storage::disk('private')->allFiles())->toBeEmpty();
});

it('publishes interleaved files in selection order even if the last file finishes first', function (): void {
    $send = $this->sendPart;
    $batch = ['field' => 'other_documents', 'count' => 2];
    $second = '%PDF-1.4 second';
    $send(0, $batch + ['index' => 1], $second)->assertExactJson(['offset' => strlen($second)]);
    $send(0, $batch)->assertExactJson(['offset' => 200000]);
    $pan = $send(0, [], '%PDF-1.4 pan')->assertOk()->json('revision');
    $send(0, $batch + ['index' => 1], $second)->assertExactJson(['offset' => strlen($second)]);
    expect($this->attachments->listing($this->agent->id, $this->slug, $this->draft))->not->toHaveKey('other_documents');
    $revision = $send(200000, $batch)->assertOk()->json('revision');
    $files = $this->attachments->restore($this->agent->id, $this->slug, $this->draft, ['other_documents' => $revision, 'pan' => $pan]);
    expect($files['other_documents'][0]->get())->toBe($this->pdf)
        ->and($files['other_documents'][1]->get())->toBe($second)
        ->and($files['pan']->get())->toBe('%PDF-1.4 pan');
});

it('rejects a part one byte above the one MiB ceiling before staging', function (): void {
    $part = UploadedFile::fake()->createWithContent('part.bin', str_repeat('Z', 1048577));
    ($this->sendPart)(0, ['size' => 2097152, 'chunk' => $part])->assertUnprocessable()->assertJsonValidationErrors('chunk');
    expect(Storage::disk('private')->allFiles())->toBeEmpty();
});
