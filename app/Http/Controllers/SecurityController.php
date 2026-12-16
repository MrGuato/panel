<?php

namespace App\Http\Controllers;

use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Machines\MachinePolicies;
use App\Support\Security\Posture;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class SecurityController extends Controller
{
    public const PAGE_SIZES = [25, 50, 100, 250];

    private const FILTERS = ['all', 'attention', 'passing'];

    public function index(Request $request, Workspace $workspace): Response
    {
        Gate::authorize('manageMachines', $workspace);

        $search = mb_strtolower(trim((string) $request->query('search')));
        $filter = in_array($request->query('filter'), self::FILTERS, true) ? (string) $request->query('filter') : 'all';
        $perPage = in_array((int) $request->query('perPage'), self::PAGE_SIZES, true) ? (int) $request->query('perPage') : 50;
        $open = (int) $request->query('machine') ?: null;

        $rows = null;
        $scan = function () use ($workspace, &$rows): Collection {
            return $rows ??= $this->rows($workspace);
        };
        $list = null;
        $listed = function () use ($scan, &$list, $search, $filter, $perPage, $open, $request) {
            if ($list !== null) {
                return $list;
            }
            $matching = $scan()
                ->filter(fn (array $row) => $filter === 'all' || $row[$filter])
                ->filter(fn (array $row) => $search === '' || str_contains(mb_strtolower($row['name']), $search))
                ->values();
            $pages = max(1, (int) ceil($matching->count() / $perPage));
            $at = $open === null ? false : $matching->search(fn (array $row) => $row['id'] === $open);
            $page = $request->has('page') || $at === false ? (int) $request->query('page', '1') : intdiv($at, $perPage) + 1;
            $page = min(max(1, $page), $pages);

            return $list = [
                'rows' => $matching->forPage($page, $perPage)->map(fn (array $row) => collect($row)->except(['attention', 'passing'])->all())->values()->all(),
                'paging' => ['page' => $page, 'pages' => $pages, 'perPage' => $perPage, 'total' => $matching->count()],
            ];
        };

        return Inertia::render('workspace/Security', [
            'workspace' => $workspace->toPageProps(),
            'filters' => ['search' => (string) $request->query('search', ''), 'filter' => $filter],
            'machines' => fn () => $listed()['rows'],
            'paging' => fn () => $listed()['paging'],
            'summary' => fn () => $this->summary($scan()),
            'open' => fn () => $open === null ? null : $this->open($workspace, $open),
        ]);
    }

    /** @return Collection<int, array<string, mixed>> */
    private function rows(Workspace $workspace): Collection
    {
        $ruled = MachinePolicies::ruled($workspace->id);
        $default = MachinePolicies::defaultFor($workspace);
        $rows = collect();

        foreach ($workspace->machines()->whereNotNull('uid')->with(['policy', 'tags'])->lazyById(100) as $machine) {
            $policy = MachinePolicies::resolve($machine, $ruled, $default)['policy'];
            $report = Posture::report($machine, $policy);
            $failing = array_values(array_filter($report['checks'], fn (array $c) => $c['status'] === 'fail'));
            $serious = collect($failing)->contains(fn (array $c) => Posture::serious($c));
            $attention = in_array($report['state'], ['incomplete', 'watch_off', 'stale'], true)
                || ($report['score'] !== null && $report['score'] < 90)
                || $serious;

            $rows->push([
                'id' => $machine->id,
                'name' => $machine->name,
                'online' => $machine->isOnline(),
                'state' => $report['state'],
                'score' => $report['score'],
                'grade' => $report['grade'],
                'issues' => count($failing),
                'top' => $failing[0] ?? null,
                'serious' => $serious,
                'attention' => $attention,
                'passing' => $report['state'] === 'scored' && ! $attention,
            ]);
        }

        return $rows->sort(fn (array $a, array $b) => [$a['score'] ?? 101, $a['name']] <=> [$b['score'] ?? 101, $b['name']])->values();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function summary(Collection $rows): array
    {
        $scored = $rows->whereNotNull('score');

        return [
            'machines' => $rows->count(),
            'scored' => $scored->count(),
            'average' => $scored->isEmpty() ? null : (int) round($scored->avg('score')),
            'serious' => $rows->where('serious', true)->count(),
            'counts' => [
                'all' => $rows->count(),
                'attention' => $rows->where('attention', true)->count(),
                'passing' => $rows->where('passing', true)->count(),
            ],
        ];
    }

    /** @return array<string, mixed>|null */
    private function open(Workspace $workspace, int $id): ?array
    {
        $machine = $workspace->machines()->whereNotNull('uid')->with(['policy', 'tags'])->find($id);
        if (! $machine instanceof Machine) {
            return null;
        }
        $policy = MachinePolicies::resolve($machine)['policy'];

        return ['id' => $machine->id, 'policy' => $policy->name, ...Posture::report($machine, $policy)];
    }
}
