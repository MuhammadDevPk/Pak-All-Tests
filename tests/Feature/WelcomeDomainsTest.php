<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ContentModule;
use App\Models\Domain;
use App\Models\DomainFlow;
use App\Models\QuestionBank;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class WelcomeDomainsTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function createPopulatedDomain(string $name, array $overrides = []): Domain
    {
        $uid = uniqid();

        return Domain::create(array_merge([
            'name' => $name,
            'slug' => str($name)->slug()->toString().'-'.$uid,
            'code' => 'DOM_'.strtoupper($uid),
            'is_active' => true,
            'requires_subscription' => true,
        ], $overrides));
    }

    protected function attachActiveFlow(Domain $domain, bool $isActive = true): DomainFlow
    {
        return DomainFlow::create([
            'domain_id' => $domain->id,
            'ui_schema' => [
                'type' => 'VerticalStack',
                'props' => ['children' => []],
            ],
            'is_active' => $isActive,
        ]);
    }

    public function test_welcome_page_dynamically_fetches_only_active_domains_with_active_flow_and_real_material(): void
    {
        $uid = uniqid();

        // 1. Populated domain with active questions
        $mcqDomain = $this->createPopulatedDomain("Populated MCQ Domain {$uid}");
        $this->attachActiveFlow($mcqDomain, true);

        $mcqModule = ContentModule::create([
            'domain_id' => $mcqDomain->id,
            'title' => 'Core Subject',
            'slug' => "core-subject-{$uid}",
            'module_type' => 'preparation',
            'is_active' => true,
        ]);

        $question = QuestionBank::create([
            'question_text' => 'Sample active question?',
            'question_type' => 'mcq',
            'payload' => ['options' => ['A', 'B'], 'correct_option_index' => 0],
            'is_active' => true,
        ]);
        $mcqModule->questions()->attach($question->id, ['sort_order' => 1, 'marks' => 1]);

        // 2. Populated domain with active PDF guide (0 questions, has file_url)
        $pdfDomain = $this->createPopulatedDomain("Populated PDF Domain {$uid}");
        $this->attachActiveFlow($pdfDomain, true);

        ContentModule::create([
            'domain_id' => $pdfDomain->id,
            'title' => 'Official Syllabus PDF',
            'slug' => "official-pdf-{$uid}",
            'module_type' => 'pdf_repo',
            'is_active' => true,
            'content_meta' => [
                'file_url' => 'https://example.com/syllabus.pdf',
            ],
        ]);

        // 3. Empty domain with active flow and active module, but 0 questions and no PDFs
        $emptyDomain = $this->createPopulatedDomain("Empty Domain {$uid}");
        $this->attachActiveFlow($emptyDomain, true);

        ContentModule::create([
            'domain_id' => $emptyDomain->id,
            'title' => 'Empty Placeholder Module',
            'slug' => "empty-module-{$uid}",
            'module_type' => 'preparation',
            'is_active' => true,
            'content_meta' => ['files' => []],
        ]);

        // 4. Domain with inactive flow
        $inactiveFlowDomain = $this->createPopulatedDomain("Inactive Flow Domain {$uid}");
        $this->attachActiveFlow($inactiveFlowDomain, false);

        $inactiveFlowModule = ContentModule::create([
            'domain_id' => $inactiveFlowDomain->id,
            'title' => 'Hidden Module',
            'slug' => "hidden-module-{$uid}",
            'module_type' => 'preparation',
            'is_active' => true,
        ]);
        $inactiveFlowModule->questions()->attach($question->id, ['sort_order' => 1, 'marks' => 1]);

        // 5. Structural parent category without flow (even if it has a stray module)
        $parentDomain = $this->createPopulatedDomain("Parent Category {$uid}");
        $this->createPopulatedDomain("Child Track {$uid}", ['parent_id' => $parentDomain->id]);

        $parentModule = ContentModule::create([
            'domain_id' => $parentDomain->id,
            'title' => 'Stray Parent Module',
            'slug' => "stray-parent-{$uid}",
            'module_type' => 'preparation',
            'is_active' => true,
        ]);
        $parentModule->questions()->attach($question->id, ['sort_order' => 1, 'marks' => 1]);

        $response = $this->get(route('home'));

        $response->assertOk();
        $response->assertInertia(function (AssertableInertia $page) use ($mcqDomain, $pdfDomain, $emptyDomain, $inactiveFlowDomain, $parentDomain): void {
            $page->component('Welcome');

            /** @var array<int, array<string, mixed>> $propsDomains */
            $propsDomains = $page->toArray()['props']['domains'] ?? [];
            $domains = collect($propsDomains);
            $slugs = $domains->pluck('slug')->all();

            $this->assertContains($mcqDomain->slug, $slugs);
            $this->assertContains($pdfDomain->slug, $slugs);
            $this->assertNotContains($emptyDomain->slug, $slugs);
            $this->assertNotContains($inactiveFlowDomain->slug, $slugs);
            $this->assertNotContains($parentDomain->slug, $slugs);

            $fetchedMcq = $domains->firstWhere('slug', $mcqDomain->slug);
            $this->assertIsArray($fetchedMcq);
            $this->assertSame(1, $fetchedMcq['total_questions']);
            $this->assertSame(1, $fetchedMcq['total_modules']);
            $this->assertSame('Core Subject (1 Question)', $fetchedMcq['features'][0]);

            $fetchedPdf = $domains->firstWhere('slug', $pdfDomain->slug);
            $this->assertIsArray($fetchedPdf);
            $this->assertSame(1, $fetchedPdf['pdf_count']);
            $this->assertSame('Official Syllabus PDF (PDF Guide)', $fetchedPdf['features'][0]);
        });
    }
}
