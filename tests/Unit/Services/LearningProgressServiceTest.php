<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Models\Certification;
use App\Models\Chapter;
use App\Models\Enrollment;
use App\Models\Part;
use App\Models\Section;
use App\Models\SectionProgress;
use App\Services\Learning\ProgressSummary;
use App\Services\LearningProgressService;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LearningProgressServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_summarize_counts_only_published_content_and_reads_for_the_enrollment(): void
    {
        $certification = Certification::factory()->published()->create();
        $enrollment = Enrollment::factory()->for($certification)->learning()->create();
        $otherEnrollment = Enrollment::factory()->for($certification)->learning()->create();
        $firstPart = Part::factory()->forCertification($certification)->published()->create();
        $firstChapter = Chapter::factory()->forPart($firstPart)->published()->create();
        Chapter::factory()->forPart($firstPart)->published()->create(); // 空の Chapter
        $secondPart = Part::factory()->forCertification($certification)->published()->create();
        $secondChapter = Chapter::factory()->forPart($secondPart)->published()->create();
        Part::factory()->forCertification($certification)->published()->create(); // 空の Part
        $firstSection = Section::factory()->forChapter($firstChapter)->published()->create();
        [$secondSection, $thirdSection, $fourthSection] = Section::factory()->forChapter($secondChapter)->published()->count(3)->create()->all();

        $draftSection = Section::factory()->forChapter($firstChapter)->draft()->create();
        $draftChapter = Chapter::factory()->forPart($firstPart)->draft()->create();
        $sectionInDraftChapter = Section::factory()->forChapter($draftChapter)->published()->create();
        $draftPart = Part::factory()->forCertification($certification)->draft()->create();
        $chapterInDraftPart = Chapter::factory()->forPart($draftPart)->published()->create();
        $sectionInDraftPart = Section::factory()->forChapter($chapterInDraftPart)->published()->create();
        $this->recordReads($enrollment, $draftSection, $sectionInDraftChapter, $sectionInDraftPart);
        $this->recordReads($otherEnrollment, $firstSection, $secondSection, $thirdSection, $fourthSection);

        $service = app(LearningProgressService::class);
        $this->assertProgress($service->summarize($enrollment), [0, 4, 0.0], [0, 3, 0.0], [0, 3, 0.0], 0.0);

        $this->recordReads($enrollment, $firstSection, $secondSection);
        $this->assertProgress($service->summarize($enrollment), [2, 4, 0.5], [1, 3, 0.3333], [1, 3, 0.3333], 0.5);

        $this->recordReads($enrollment, $thirdSection, $fourthSection);
        $this->assertProgress($service->summarize($enrollment), [4, 4, 1.0], [2, 3, 0.6667], [2, 3, 0.6667], 1.0);
    }

    public function test_summarize_returns_zero_for_a_certification_without_published_content(): void
    {
        $certification = Certification::factory()->published()->create();
        $enrollment = Enrollment::factory()->for($certification)->learning()->create();
        $part = Part::factory()->forCertification($certification)->draft()->create();
        $chapter = Chapter::factory()->forPart($part)->draft()->create();
        $section = Section::factory()->forChapter($chapter)->draft()->create();
        $this->recordReads($enrollment, $section);

        $progress = app(LearningProgressService::class)->summarize($enrollment);

        $this->assertProgress($progress, [0, 0, 0.0], [0, 0, 0.0], [0, 0, 0.0], 0.0);
    }

    public function test_batch_section_ratios_separates_enrollments_and_defaults_to_zero(): void
    {
        $certification = Certification::factory()->published()->create();
        $partial = Enrollment::factory()->for($certification)->learning()->create();
        $completed = Enrollment::factory()->for($certification)->learning()->create();
        $empty = Enrollment::factory()->for(Certification::factory()->published())->learning()->create();
        $part = Part::factory()->forCertification($certification)->published()->create();
        $chapter = Chapter::factory()->forPart($part)->published()->create();
        [$first, $second, $third] = Section::factory()->forChapter($chapter)->published()->count(3)->create()->all();
        $this->recordReads($partial, $first);
        $this->recordReads($completed, $first, $second, $third);

        $service = app(LearningProgressService::class);
        $enrollments = new Collection([$partial, $completed, $empty]);
        $ratios = $this->withExpectedQueryCount(1, fn () => $service->batchSectionRatios($enrollments));

        $this->assertSame([$partial->id => 0.3333, $completed->id => 1.0, $empty->id => 0.0], $ratios);
    }

    public function test_batch_section_ratios_returns_empty_without_querying(): void
    {
        $service = app(LearningProgressService::class);

        $this->assertSame([], $this->withExpectedQueryCount(0, fn () => $service->batchSectionRatios(new Collection)));
    }

    public function test_part_chapter_progress_uses_published_totals_and_enrollment_reads(): void
    {
        $certification = Certification::factory()->published()->create();
        $enrollment = Enrollment::factory()->for($certification)->learning()->create();
        $otherEnrollment = Enrollment::factory()->for($certification)->learning()->create();
        $part = Part::factory()->forCertification($certification)->published()->create();
        $empty = Chapter::factory()->forPart($part)->published()->create(['order' => 2]);
        $partial = Chapter::factory()->forPart($part)->published()->create(['order' => 1]);
        $draftChapter = Chapter::factory()->forPart($part)->draft()->create(['order' => 3]);
        [$first, $second, $third] = Section::factory()->forChapter($partial)->published()->count(3)->create()->all();
        $draftSection = Section::factory()->forChapter($partial)->draft()->create();
        $draftChapterSection = Section::factory()->forChapter($draftChapter)->published()->create();
        $this->recordReads($enrollment, $first, $second, $draftSection, $draftChapterSection);
        $this->recordReads($otherEnrollment, $third);

        $service = app(LearningProgressService::class);
        $chapters = $this->withExpectedQueryCount(1, fn () => $service->publishedChaptersWithSectionTotals($part));
        $this->assertSame([$partial->id, $empty->id], $chapters->modelKeys());
        $this->assertSame([3, 0], $chapters->pluck('sections_total_count')->all());

        $progress = $this->withExpectedQueryCount(1, fn () => $service->summarizeChapters($enrollment, $chapters));

        $this->assertSame([
            $partial->id => ['total' => 3, 'done' => 2, 'isCompleted' => false, 'ratio' => 67],
            $empty->id => ['total' => 0, 'done' => 0, 'isCompleted' => false, 'ratio' => 0],
        ], $progress);
    }

    public function test_summarize_chapters_returns_empty_without_querying(): void
    {
        $enrollment = Enrollment::factory()->learning()->create();
        $service = app(LearningProgressService::class);

        $this->assertSame([], $this->withExpectedQueryCount(0, fn () => $service->summarizeChapters($enrollment, new Collection)));
    }

    private function recordReads(Enrollment $enrollment, Section ...$sections): void
    {
        foreach ($sections as $section) {
            SectionProgress::factory()->forEnrollment($enrollment)->forSection($section)->create();
        }
    }

    /**
     * @param array{int, int, float} $sections
     * @param array{int, int, float} $chapters
     * @param array{int, int, float} $parts
     */
    private function assertProgress(ProgressSummary $progress, array $sections, array $chapters, array $parts, float $overall): void
    {
        $this->assertSame($sections, [$progress->sectionsCompleted, $progress->sectionsTotal, $progress->sectionCompletionRatio]);
        $this->assertSame($chapters, [$progress->chaptersCompleted, $progress->chaptersTotal, $progress->chapterCompletionRatio]);
        $this->assertSame($parts, [$progress->partsCompleted, $progress->partsTotal, $progress->partCompletionRatio]);
        $this->assertSame($overall, $progress->overallCompletionRatio);
    }

    /**
     * @template T
     *
     * @param Closure(): T $callback
     *
     * @return T
     */
    private function withExpectedQueryCount(int $expected, Closure $callback): mixed
    {
        $connection = DB::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        try {
            $result = $callback();
            $this->assertCount($expected, $connection->getQueryLog());

            return $result;
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }
    }
}
