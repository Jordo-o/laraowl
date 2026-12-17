<?php

use App\Jobs\ApplyCloudflareSecurityBlock;
use App\Models\Project;
use App\Services\IngestService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

test('a qualifying security detection creates a temporary hostname-scoped Cloudflare rule', function () {
    $zone = str_repeat('a', 32);
    $project = Project::factory()->create([
        'url' => 'https://app.example.com',
        'settings' => [
            'security_response' => ['cloudflare_block_level' => 'high'],
            'cloudflare' => ['api_token' => 'fake-token', 'zone_id' => $zone],
        ],
    ]);
    $record = $project->records()->create(['type' => 'request', 'payload' => [], 'created_at' => now()]);
    $endpoint = "https://api.cloudflare.com/client/v4/zones/$zone/rulesets";
    Http::preventStrayRequests();
    Http::fake([
        "$endpoint/phases/http_request_firewall_custom/entrypoint" => Http::response([
            'success' => true,
            'result' => ['id' => 'example-ruleset', 'rules' => []],
        ]),
        "$endpoint/example-ruleset/rules" => Http::response(['success' => true], 201),
    ]);

    (new ApplyCloudflareSecurityBlock($project->id, $record->id, '1.1.1.1', 'medium'))->handle();
    Http::assertNothingSent();

    (new ApplyCloudflareSecurityBlock($project->id, $record->id, '1.1.1.1', 'high'))->handle();

    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && $request['action'] === 'block'
        && str_contains($request['expression'], 'ip.src eq 1.1.1.1')
        && str_contains($request['expression'], 'http.host eq "app.example.com"')
        && str_contains($request['expression'], 'http.request.timestamp.sec lt '));

    expect($record->refresh()->payload['_security_cloudflare_block']['status'])->toBe('active');
});


test('batched ingest respects project security thresholds and queues Cloudflare blocks after commit', function (bool $enabled) {
    Bus::fake([ApplyCloudflareSecurityBlock::class]);
    $project = Project::factory()->create([
        'settings' => ['security_response' => [
            'issue_level' => $enabled ? 'high' : 'off',
            'cloudflare_block_level' => $enabled ? 'high' : 'off',
        ]],
    ]);

    $normal = ['t' => 'request', 'status_code' => 200, 'ip' => '1.1.1.1'];
    $suspect = [...$normal, 'headers' => ['user-agent' => 'nikto']];
    app(IngestService::class)->ingest($project, [$normal, $suspect, $normal, $suspect, $normal]);

    $records = $project->records()->orderBy('id')->get();

    expect($records)->toHaveCount(5)
        ->and($records[0]->payload)->not->toHaveKey('_security_score')
        ->and($records[1]->payload['_security_score'])->toBe(40)
        ->and($records[1]->issue_id)->toBeNull()
        ->and($records[2]->payload)->not->toHaveKey('_security_score')
        ->and($records[3]->payload['_security_score'])->toBe(80)
        ->and($records[4]->payload)->not->toHaveKey('_security_score');

    if ($enabled) {
        expect($records[3]->issue_id)->not->toBeNull();
        Bus::assertDispatchedTimes(ApplyCloudflareSecurityBlock::class, 1);
        Bus::assertDispatched(ApplyCloudflareSecurityBlock::class, fn ($job) => $job->afterCommit === true);
    } else {
        expect($records[3]->issue_id)->toBeNull();
        Bus::assertNotDispatched(ApplyCloudflareSecurityBlock::class);
    }
})->with([true, false]);
