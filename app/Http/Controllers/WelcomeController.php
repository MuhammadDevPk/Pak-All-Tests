<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ContentModule;
use App\Models\Domain;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Inertia\Inertia;
use Inertia\Response;

class WelcomeController extends Controller
{
    public function __invoke(): Response
    {
        $domains = Domain::query()
            ->eligibleForSubscription()
            ->whereHas('flow', fn (Builder $query) => $query->where('is_active', true))
            ->whereHas('contentModules', fn (Builder $query) => $query->where('is_active', true))
            ->with([
                'parent:id,name,slug',
                'contentModules' => fn (HasMany $query) => $query
                    ->where('is_active', true)
                    ->withCount(['questions' => fn (Builder $q) => $q->where('is_active', true)])
                    ->orderBy('sort_order')
                    ->orderBy('id'),
            ])
            ->orderBy('id')
            ->get()
            ->map(function (Domain $domain): ?array {
                $populatedModules = $domain->contentModules
                    ->filter(fn (ContentModule $module): bool => $module->hasMaterial())
                    ->values();

                if ($populatedModules->isEmpty()) {
                    return null;
                }

                $totalQuestions = (int) $populatedModules->sum('questions_count');
                $pdfCount = $populatedModules->where('module_type', 'pdf_repo')->count();

                $features = $populatedModules
                    ->take(4)
                    ->map(function (ContentModule $module): string {
                        $title = trim($module->title);
                        $count = (int) ($module->questions_count ?? 0);

                        if ($module->module_type === 'pdf_repo') {
                            return "{$title} (PDF Guide)";
                        }

                        return $count > 0
                            ? "{$title} ({$count} ".($count === 1 ? 'Question' : 'Questions').')'
                            : $title;
                    })
                    ->all();

                $summaryParts = [];

                if ($totalQuestions > 0) {
                    $summaryParts[] = number_format($totalQuestions).' verified questions';
                }

                if ($pdfCount > 0) {
                    $summaryParts[] = $pdfCount.' PDF '.($pdfCount === 1 ? 'guide' : 'guides');
                }

                $summaryParts[] = $populatedModules->count().' active '.($populatedModules->count() === 1 ? 'module' : 'modules');

                return [
                    'id' => $domain->id,
                    'name' => $domain->name,
                    'slug' => $domain->slug,
                    'badge' => $domain->parent?->name ?? $domain->code ?? 'Official Program',
                    'description' => 'Interactive preparation track featuring '.implode(', ', $summaryParts).'.',
                    'features' => $features,
                    'total_questions' => $totalQuestions,
                    'total_modules' => $populatedModules->count(),
                    'pdf_count' => $pdfCount,
                ];
            })
            ->filter()
            ->values()
            ->all();

        return Inertia::render('Welcome', [
            'domains' => $domains,
        ]);
    }
}
