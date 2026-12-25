<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Lab;
use App\Services\PublicCveService;
use App\Services\SharedPageCache;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\View\View;

class CveController extends Controller
{
    public function index(Request $request, PublicCveService $cves): View
    {
        $text = static fn (string $key): string => is_string($value = $request->query($key)) ? trim(mb_scrub($value)) : '';

        $categories = SharedPageCache::catalog()->keyBy('id');

        $search = mb_substr($text('search'), 0, 100);
        $severity = strtoupper($text('severity'));
        $severity = in_array($severity, PublicCveService::SEVERITIES, true) ? $severity : null;
        $categoryId = $categories->has($text('category')) ? $text('category') : null;
        $hotOnly = $text('hot') === '1';
        $page = min(Paginator::resolveCurrentPage(), 100000);

        $result = $cves->search($search, $categoryId, $severity, $hotOnly, $page);

        return view('cve.index', [
            'articles' => (new LengthAwarePaginator($result['items'], $result['total'], PublicCveService::PER_PAGE, $page, [
                'path' => $request->url(),
            ]))->withQueryString(),
            'categories' => $categories,
            'search' => $search,
            'severity' => $severity,
            'categoryId' => $categoryId,
            'hotOnly' => $hotOnly,
            'degraded' => $cves->degraded,
        ]);
    }

    public function show(string $cveId, PublicCveService $cves): Response
    {
        $cve = $cves->find($cveId);
        abort_if($cve === null && ! $cves->degraded, 404);

        $category = Category::find($cve['category_id'] ?? null);

        return response()->view('cve.show', [
            'cveId' => strtoupper($cveId),
            'cve' => $cve,
            'category' => $category,
            'relatedLabs' => $category ? Lab::where('category_id', $category->id)->orderBy('sort_order')->limit(5)->get() : collect(),
            'degraded' => $cves->degraded,
        ], $cve === null ? 503 : 200);
    }
}
