<?php

declare(strict_types=1);

use App\Models\ContentModule;
use App\Models\Domain;
use App\Models\DomainFlow;
use App\Models\QuestionBank;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Inertia\Testing\AssertableInertia;

uses(DatabaseTransactions::class);

function createPopulatedDomain(string $name, array $overrides = []): Domain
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

function attachActiveFlow(Domain $domain, bool $isActive = true): DomainFlow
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

test('welcome page dynamically fetches only active domains with active flow and real material', function () {
    $uid = uniqid();

    // 1. Populated domain with active questions
    $mcqDomain = createPopulatedDomain("Populated MCQ Domain {$uid}");
    attachActiveFlow($mcqDomain, true);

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
    $pdfDomain = createPopulatedDomain("Populated PDF Domain {$uid}");
    attachActiveFlow($pdfDomain, true);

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
    $emptyDomain = createPopulatedDomain("Empty Domain {$uid}");
    attachActiveFlow($emptyDomain, true);

    ContentModule::create([
        'domain_id' => $emptyDomain->id,
        'title' => 'Empty Placeholder Module',
        'slug' => "empty-module-{$uid}",
        'module_type' => 'preparation',
        'is_active' => true,
        'content_meta' => ['files' => []],
    ]);

    // 4. Domain with inactive flow
    $inactiveFlowDomain = createPopulatedDomain("Inactive Flow Domain {$uid}");
    attachActiveFlow($inactiveFlowDomain, false);

    $inactiveFlowModule = ContentModule::create([
        'domain_id' => $inactiveFlowDomain->id,
        'title' => 'Hidden Module',
        'slug' => "hidden-module-{$uid}",
        'module_type' => 'preparation',
        'is_active' => true,
    ]);
    $inactiveFlowModule->questions()->attach($question->id, ['sort_order' => 1, 'marks' => 1]);

    // 5. Structural parent category without flow (even if it has a stray module)
    $parentDomain = createPopulatedDomain("Parent Category {$uid}");
    createPopulatedDomain("Child Track {$uid}", ['parent_id' => $parentDomain->id]);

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
    $response->assertInertia(function (AssertableInertia $page) use ($mcqDomain, $pdfDomain, $emptyDomain, $inactiveFlowDomain, $parentDomain) {
        $page->component('Welcome');

        $domains = collect($page->toArray()['props']['domains'] ?? []);
        $slugs = $domains->pluck('slug')->all();

        expect($slugs)
            ->toContain($mcqDomain->slug)
            ->toContain($pdfDomain->slug)
            ->not->toContain($emptyDomain->slug)
            ->not->toContain($inactiveFlowDomain->slug)
            ->not->toContain($parentDomain->slug);

        $fetchedMcq = $domains->firstWhere('slug', $mcqDomain->slug);
        expect($fetchedMcq['total_questions'])->toBe(1)
            ->and($fetchedMcq['total_modules'])->toBe(1)
            ->and($fetchedMcq['features'][0])->toBe('Core Subject (1 Question)');

        $fetchedPdf = $domains->firstWhere('slug', $pdfDomain->slug);
        expect($fetchedPdf['pdf_count'])->toBe(1)
            ->and($fetchedPdf['features'][0])->toBe('Official Syllabus PDF (PDF Guide)');
    });
});
