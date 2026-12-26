<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Certificate;

use App\Enums\EnrollmentStatus;
use App\Exceptions\Certification\CertificateAlreadyIssuedException;
use App\Exceptions\Certification\CertificatePdfGenerationException;
use App\Exceptions\Certification\EnrollmentNotPassedException;
use App\Models\Certificate;
use App\Models\Enrollment;
use App\Models\Certification;
use App\Models\User;
use App\Services\CertificatePdfService;
use App\UseCases\Certificate\IssueAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class IssueActionTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Mockery::close();
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_issues_certificate_for_passed_enrollment(): void
    {
        Storage::fake('private');
        Carbon::setTestNow(Carbon::parse('2026-05-14 10:00:00'));

        $enrollment = Enrollment::factory()->passed()->create();

        $action = $this->app->make(IssueAction::class);
        $certificate = $action($enrollment);

        $this->assertNotNull($certificate);
        $this->assertSame($enrollment->user_id, $certificate->user_id);
        $this->assertSame($enrollment->id, $certificate->enrollment_id);
        $this->assertSame($enrollment->certification_id, $certificate->certification_id);
        $this->assertDatabaseHas('certificates', ['id' => $certificate->id]);
        $this->assertSame('certificates/'.$certificate->id.'.pdf', $certificate->pdf_path);
        Storage::disk('private')->assertExists($certificate->pdf_path);
        $this->assertStringStartsWith('%PDF-', Storage::disk('private')->get($certificate->pdf_path));
    }

    public function test_throws_when_enrollment_not_passed(): void
    {
        $enrollment = Enrollment::factory()->learning()->create();

        $action = $this->app->make(IssueAction::class);

        $this->expectException(EnrollmentNotPassedException::class);

        $action($enrollment);
    }

    public function test_throws_when_passed_status_but_passed_at_is_null(): void
    {
        $enrollment = Enrollment::factory()->create([
            'status' => EnrollmentStatus::Passed->value,
            'passed_at' => null,
        ]);

        $action = $this->app->make(IssueAction::class);

        $this->expectException(EnrollmentNotPassedException::class);

        $action($enrollment);
    }

    public function test_throws_already_issued_on_duplicate_enrollment_call(): void
    {
        Storage::fake('private');

        $enrollment = Enrollment::factory()->passed()->create();

        $action = $this->app->make(IssueAction::class);
        $action($enrollment);

        $this->expectException(CertificateAlreadyIssuedException::class);

        $action($enrollment);
    }

    public function test_only_one_certificate_remains_after_duplicate_call_attempt(): void
    {
        Storage::fake('private');

        $enrollment = Enrollment::factory()->passed()->create();

        $action = $this->app->make(IssueAction::class);
        $action($enrollment);

        try {
            $action($enrollment);
        } catch (CertificateAlreadyIssuedException $e) {
            // expected
        }

        $this->assertSame(1, Certificate::query()->where('enrollment_id', $enrollment->id)->count());
        $this->assertCount(1, Storage::disk('private')->allFiles('certificates'));
    }

    public function test_japanese_pdf_embeds_font_has_landscape_page_and_is_immutable(): void
    {
        Storage::fake('private');
        Storage::fake('public');
        $student = User::factory()->student()->create(['name' => '受講生花子']);
        $certification = Certification::factory()->published()->create(['name' => '基本情報技術者試験']);
        $enrollment = Enrollment::factory()->for($student)->for($certification)->passed()->create();

        $certificate = app(IssueAction::class)($enrollment);
        $bytes = Storage::disk('private')->get($certificate->pdf_path);

        $this->assertStringStartsWith('%PDF-', $bytes);
        $this->assertStringContainsString('/FontFile2', $bytes);
        $this->assertSame(1, preg_match('/\/MediaBox\s*\[\s*0(?:\.0+)?\s+0(?:\.0+)?\s+(\d+(?:\.\d+)?)\s+(\d+(?:\.\d+)?)/', $bytes, $matches));
        $this->assertEqualsWithDelta(841.89, (float) $matches[1], 2);
        $this->assertEqualsWithDelta(595.28, (float) $matches[2], 2);
        Storage::disk('public')->assertMissing($certificate->pdf_path);

        $student->update(['name' => '変更後の氏名']);
        $certification->update(['name' => '変更後の資格名']);
        try {
            app(IssueAction::class)($enrollment->refresh());
            $this->fail('Duplicate issue must be rejected.');
        } catch (CertificateAlreadyIssuedException) {
            // expected
        }
        $this->assertSame($bytes, Storage::disk('private')->get($certificate->pdf_path));
        $this->assertDatabaseCount('certificates', 1);
    }

    public function test_renderer_failure_rolls_back_certificate_without_changing_passed_enrollment(): void
    {
        Storage::fake('private');
        $enrollment = Enrollment::factory()->passed()->create();
        $this->mock(CertificatePdfService::class, function ($mock) {
            $mock->shouldReceive('render')->once()->andThrow(new \RuntimeException('simulated render failure'));
        });

        try {
            app(IssueAction::class)($enrollment);
            $this->fail('CertificatePdfGenerationException expected.');
        } catch (CertificatePdfGenerationException) {
            // expected
        }

        $this->assertDatabaseCount('certificates', 0);
        $this->assertSame([], Storage::disk('private')->allFiles('certificates'));
        $this->assertSame(EnrollmentStatus::Passed, $enrollment->fresh()->status);
    }

    public function test_failed_write_removes_partial_file_and_rolls_back_record(): void
    {
        $disk = Storage::fake('private');
        $enrollment = Enrollment::factory()->passed()->create();
        $this->mock(CertificatePdfService::class, function ($mock) {
            $mock->shouldReceive('render')->once()->andReturn("%PDF-1.4\n%%EOF");
        });
        $failingDisk = Mockery::mock($disk)->makePartial();
        $failingDisk->shouldReceive('put')->once()->andReturnUsing(function ($path) use ($disk) {
            $disk->put($path, 'partial write');

            return false;
        });
        Storage::set('private', $failingDisk);

        try {
            app(IssueAction::class)($enrollment);
            $this->fail('CertificatePdfGenerationException expected.');
        } catch (CertificatePdfGenerationException) {
            // expected
        }

        $this->assertDatabaseCount('certificates', 0);
        $this->assertSame([], $disk->allFiles('certificates'));
    }
}
