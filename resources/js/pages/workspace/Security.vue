<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { Head, Link, router } from '@inertiajs/vue3';
import { ChevronDown } from '@lucide/vue';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashHeader from '@/components/dash/DashHeader.vue';
import DashTable from '@/components/dash/DashTable.vue';
import DashTd from '@/components/dash/DashTd.vue';
import DashTh from '@/components/dash/DashTh.vue';
import DashTr from '@/components/dash/DashTr.vue';
import EmptyArt from '@/components/dash/EmptyArt.vue';
import FilterPills from '@/components/dash/FilterPills.vue';
import SearchWell from '@/components/dash/SearchWell.vue';
import TablePagination from '@/components/dash/TablePagination.vue';
import { onWorkspace } from '@/lib/workspaceRoute';
import machinesRoutes from '@/routes/workspace/machines';
import securityRoutes from '@/routes/workspace/security';
import type { Workspace } from '@/types';

type Severity = 'critical' | 'high' | 'medium' | 'low';
type State = 'scored' | 'incomplete' | 'watch_off' | 'stale' | 'waiting';
type Filter = 'all' | 'attention' | 'passing';

type Check = {
    key: string;
    severity: Severity;
    status: 'pass' | 'fail' | 'unknown';
    params: Record<string, string | number>;
};

type Row = {
    id: number;
    name: string;
    online: boolean;
    state: State;
    score: number | null;
    grade: string | null;
    issues: number;
    top: Check | null;
};

const props = defineProps<{
    workspace: Workspace;
    filters: { search: string; filter: Filter };
    machines: Row[];
    paging: { page: number; pages: number; perPage: number; total: number };
    summary: {
        machines: number;
        scored: number;
        average: number | null;
        serious: number;
        counts: Record<Filter, number>;
    };
    open: {
        id: number;
        policy: string;
        state: State;
        checks: Check[];
    } | null;
}>();

const sshReload =
    'Keep your current session open, check with sshd -t, then reload SSH (ssh on Debian and Ubuntu, sshd elsewhere). Close that session only once a new sign-in works.';

const copy: Record<
    string,
    { label: string; fail: (p: Record<string, string>) => string; fix: string }
> = {
    ssh_password: {
        label: 'SSH password sign-in',
        fail: () => trans('Password sign-in is on'),
        fix: 'Once key sign-in works, put PasswordAuthentication no and KbdInteractiveAuthentication no in /etc/ssh/sshd_config.d/00-hardening.conf, so it loads before other files there.',
    },
    ssh_root: {
        label: 'SSH root sign-in',
        fail: (p) =>
            p.password === 'unknown'
                ? trans('Root can sign in over SSH, and it may take a password')
                : trans('Root can sign in over SSH with a password'),
        fix: 'Once key sign-in works for root or a sudo user, put PermitRootLogin prohibit-password in /etc/ssh/sshd_config.d/00-hardening.conf, or PermitRootLogin no if nobody needs root over SSH. It loads before other files there, so their settings don’t win.',
    },
    sign_ins: {
        label: 'Failed sign-ins',
        fail: (p) =>
            trans(
                ':failed failed SSH connections from :sources addresses in the last :minutes minutes',
                p,
            ),
        fix: 'Once key sign-in works, turn off password sign-in as under SSH password sign-in, or add fail2ban so addresses that keep failing are blocked.',
    },
    exposed: {
        label: 'Databases on the internet',
        fail: (p) =>
            [
                p.services &&
                    trans('Open to the internet: :services', {
                        services: p.services,
                    }),
                p.unsure &&
                    trans('May be reachable from the internet: :services', {
                        services: p.unsure,
                    }),
            ]
                .filter(Boolean)
                .join('. '),
        fix: 'Make them listen on 127.0.0.1 or a private network, or close the ports on the Ports tab.',
    },
    cleartext: {
        label: 'Unencrypted remote access',
        fail: (p) => trans('Listening: :services', p),
        fix: 'Turn off Telnet, FTP and the r-services, and use SSH or SFTP.',
    },
    firewall: {
        label: 'Firewall',
        fail: () => trans('No firewall is on'),
        fix: 'Allow SSH and the ports your sites and apps use, then turn on ufw or firewalld. The machine’s Ports tab shows what’s listening.',
    },
    security_updates: {
        label: 'Security updates',
        fail: (p) => trans(':count waiting', p),
        fix: 'Install them from the Updates tab.',
    },
    auto_updates: {
        label: 'Automatic updates',
        fail: () => trans('Automatic security updates are off'),
        fix: 'Debian and Ubuntu: install unattended-upgrades, then run dpkg-reconfigure -plow unattended-upgrades. RHEL 8 and 9: install dnf-automatic and enable dnf-automatic-install.timer. Fedora 41 and later: install dnf5-plugin-automatic, set apply_updates = yes in /etc/dnf/automatic.conf and enable dnf5-automatic.timer.',
    },
    reboot: {
        label: 'Reboot',
        fail: () => trans('Needed to finish installing updates'),
        fix: 'Reboot when it suits you, so the patched kernel and libraries load.',
    },
};

const sshChecks = ['ssh_password', 'ssh_root', 'sign_ins'];

const severityLabel: Record<Severity, string> = {
    critical: 'Critical',
    high: 'High',
    medium: 'Medium',
    low: 'Low',
};

const severityTone: Record<Severity, string> = {
    critical: 'text-status-down',
    high: 'text-status-down',
    medium: 'text-status-pending',
    low: 'text-fg-muted',
};

const stateLabel: Record<State, string> = {
    scored: '',
    incomplete: 'Incomplete',
    watch_off: 'Checks off',
    stale: 'Stale',
    waiting: '',
};

const stateDetail: Record<State, string> = {
    scored: 'No issues found',
    incomplete: 'Not enough data to score yet',
    watch_off: 'Security checks are off in its policy',
    stale: 'No report for over a day',
    waiting: 'Waiting for the first report',
};

function detail(check: Check): string {
    if (check.status !== 'fail') return '';
    const params = Object.fromEntries(
        Object.entries(check.params).map(([key, value]) => [
            key,
            String(value),
        ]),
    );

    return copy[check.key]?.fail(params) ?? check.key;
}

function scoreTone(score: number | null): string {
    if (score === null) return 'text-fg-faint';
    if (score >= 90) return 'text-status-live';
    if (score >= 70) return 'text-status-pending';

    return 'text-status-down';
}

const search = ref(props.filters.search);
const filter = ref<Filter>(props.filters.filter);
const opening = ref<number | null>(props.open?.id ?? null);

const pills = computed(() => [
    {
        value: 'all' as const,
        label: trans('All'),
        count: props.summary.counts.all,
    },
    {
        value: 'attention' as const,
        label: trans('Needs attention'),
        count: props.summary.counts.attention,
    },
    {
        value: 'passing' as const,
        label: trans('Passing'),
        count: props.summary.counts.passing,
    },
]);

function load(
    changes: { page?: number; perPage?: number; machine?: number | null },
    only: string[],
): void {
    const query: Record<string, string | number> = {
        page: changes.page ?? props.paging.page,
        perPage: changes.perPage ?? props.paging.perPage,
    };
    if (search.value.trim()) query.search = search.value.trim();
    if (filter.value !== 'all') query.filter = filter.value;
    const machine =
        changes.machine === undefined ? opening.value : changes.machine;
    if (machine !== null) query.machine = machine;

    router.get(
        onWorkspace(securityRoutes.index(props.workspace.slug)).url,
        query,
        { only, preserveState: true, preserveScroll: true, replace: true },
    );
}

const list = ['machines', 'paging', 'summary', 'filters'];

let searchTimer: ReturnType<typeof setTimeout> | undefined;
watch(search, () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => load({ page: 1 }, list), 250);
});
watch(filter, () => load({ page: 1 }, list));
onBeforeUnmount(() => clearTimeout(searchTimer));

function toggle(row: Row): void {
    opening.value = opening.value === row.id ? null : row.id;
    load({ machine: opening.value }, ['open']);
}

function machineHref(id: number, settings = false) {
    const route = settings ? machinesRoutes.settings : machinesRoutes.show;

    return onWorkspace(route({ workspace: props.workspace.slug, machine: id }));
}

const machinesHref = computed(
    () => onWorkspace(machinesRoutes.index(props.workspace.slug)).url,
);
</script>

<template>
    <Head :title="$t('Security')" />

    <DashHeader :crumbs="[{ label: $t('Security') }]" />

    <div
        v-if="!summary.machines"
        class="flex min-h-full flex-col items-center justify-center gap-5 px-6 py-16 text-center"
    >
        <EmptyArt kind="project-graph" />
        <div class="flex max-w-sm flex-col gap-1">
            <h1 class="text-[15px]/6 font-medium text-fg-primary">
                {{ $t('No machines yet') }}
            </h1>
            <p class="text-[13px]/5 text-pretty text-fg-tertiary">
                {{ $t('Connect a machine to see its security score.') }}
            </p>
        </div>
        <DashButton
            icon="machines-fill"
            :label="$t('Go to Machines')"
            :href="machinesHref"
        />
    </div>

    <div v-else class="flex min-h-full flex-col">
        <div
            class="flex min-h-14 flex-wrap items-center gap-2 px-5 py-3 lg:flex-nowrap lg:py-0"
        >
            <SearchWell
                v-model="search"
                :placeholder="$t('Search machines')"
                :width="260"
                class="max-sm:w-full!"
            />
            <FilterPills
                v-model="filter"
                :label="$t('Filter machines')"
                :options="pills"
            />
            <div class="flex-1 max-lg:hidden" />
            <div
                class="flex flex-wrap gap-x-5 gap-y-1 text-[12.5px]/4 whitespace-nowrap text-fg-muted"
            >
                <span>
                    {{ $t('Average score') }}
                    <span
                        class="ml-1 font-medium tabular-nums"
                        :class="scoreTone(summary.average)"
                        >{{ summary.average ?? '–' }}</span
                    >
                </span>
                <span>
                    {{ $t('Machines with critical or high issues') }}
                    <span
                        class="ml-1 font-medium text-fg-primary tabular-nums"
                        >{{ summary.serious }}</span
                    >
                </span>
                <span>
                    {{ $t('Machines scored') }}
                    <span class="ml-1 font-medium text-fg-primary tabular-nums"
                        >{{ summary.scored }} / {{ summary.machines }}</span
                    >
                </span>
            </div>
        </div>

        <DashTable class="border-t-[0.5px] border-edge">
            <template #head>
                <DashTh icon="machines-fill" :width="260" first>{{
                    $t('Machine')
                }}</DashTh>
                <DashTh icon="activity-fill" :width="120">{{
                    $t('Score')
                }}</DashTh>
                <DashTh icon="info-fill" :width="100">{{
                    $t('Issues')
                }}</DashTh>
                <DashTh icon="lock-fill" fill class="border-r-0!">{{
                    $t('Top issue')
                }}</DashTh>
            </template>

            <template v-for="row in machines" :key="row.id">
                <DashTr
                    clickable
                    tabindex="0"
                    class="focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-(--ds-ring)"
                    :aria-expanded="opening === row.id"
                    @click="toggle(row)"
                    @keydown.enter.self.prevent="toggle(row)"
                    @keydown.space.self.prevent="toggle(row)"
                >
                    <DashTd first>
                        <ChevronDown
                            class="size-3 shrink-0 text-fg-muted transition-transform"
                            :class="{ '-rotate-90': opening !== row.id }"
                            :stroke-width="2"
                        />
                        <span
                            class="truncate font-medium tracking-[-0.01em] text-fg-primary"
                            >{{ row.name }}</span
                        >
                        <span
                            v-if="!row.online"
                            class="text-[12px]/4 text-fg-faint"
                            >{{ $t('Offline') }}</span
                        >
                    </DashTd>
                    <DashTd>
                        <span
                            v-if="row.score !== null"
                            class="font-medium tabular-nums"
                            :class="scoreTone(row.score)"
                        >
                            {{ row.score }}
                            <span class="ml-1 text-fg-muted">{{
                                row.grade
                            }}</span>
                        </span>
                        <span v-else class="text-fg-muted">{{
                            stateLabel[row.state]
                                ? $t(stateLabel[row.state])
                                : '–'
                        }}</span>
                    </DashTd>
                    <DashTd>
                        <span class="text-fg-primary tabular-nums">{{
                            row.issues
                        }}</span>
                    </DashTd>
                    <DashTd class="border-r-0!">
                        <span
                            v-if="
                                ['stale', 'waiting', 'watch_off'].includes(
                                    row.state,
                                ) || !row.top
                            "
                            class="truncate"
                            >{{ $t(stateDetail[row.state]) }}</span
                        >
                        <span v-else class="truncate">
                            <span
                                class="mr-1.5 font-medium"
                                :class="severityTone[row.top.severity]"
                                >{{ $t(severityLabel[row.top.severity]) }}</span
                            >
                            {{ detail(row.top) }}
                        </span>
                    </DashTd>
                </DashTr>

                <tr v-if="opening === row.id && open?.id === row.id">
                    <td
                        colspan="4"
                        class="border-b-[0.5px] border-b-edge bg-surface-card-footer px-5 py-3 pl-11 text-[13px]/5"
                    >
                        <p
                            v-if="open.state === 'watch_off'"
                            class="max-w-[68rem] pb-1.5 text-fg-secondary"
                        >
                            {{
                                $t(
                                    'Security checks are off in :policy, so SSH settings, sign-ins and automatic updates aren’t read. Turn them on in that policy, or pick another policy in the machine’s settings.',
                                    { policy: open.policy },
                                )
                            }}
                            <Link
                                :href="machineHref(row.id, true)"
                                class="font-medium text-fg-primary underline-offset-4 hover:underline focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                                >{{ $t('Machine settings') }}</Link
                            >
                        </p>
                        <div
                            v-for="check in open.checks"
                            :key="check.key"
                            class="grid grid-cols-[5rem_15rem_minmax(0,46rem)] gap-x-4 gap-y-0.5 py-1.5 whitespace-normal"
                        >
                            <span
                                class="font-medium"
                                :class="
                                    check.status === 'fail'
                                        ? severityTone[check.severity]
                                        : check.status === 'pass'
                                          ? 'text-status-live'
                                          : 'text-fg-faint'
                                "
                                >{{
                                    check.status === 'fail'
                                        ? $t(severityLabel[check.severity])
                                        : check.status === 'pass'
                                          ? $t('Passed')
                                          : $t('Unknown')
                                }}</span
                            >
                            <span class="text-fg-primary">{{
                                $t(copy[check.key]?.label ?? check.key)
                            }}</span>
                            <span class="text-fg-secondary">{{
                                detail(check)
                            }}</span>
                            <span
                                v-if="
                                    check.status === 'fail' && copy[check.key]
                                "
                                class="col-start-3 text-fg-muted"
                            >
                                {{ $t(copy[check.key].fix) }}
                                <template
                                    v-if="sshChecks.includes(check.key)"
                                    >{{ ' ' + $t(sshReload) }}</template
                                >
                            </span>
                        </div>
                        <Link
                            :href="machineHref(row.id)"
                            class="mt-1 inline-block font-medium text-fg-primary underline-offset-4 hover:underline focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                        >
                            {{ $t('Open machine') }}
                        </Link>
                    </td>
                </tr>
            </template>

            <tr v-if="machines.length === 0">
                <td
                    colspan="4"
                    class="h-26 border-b-[0.5px] border-b-edge text-center text-[13px]/5 text-fg-muted"
                >
                    {{ $t('No machines match.') }}
                </td>
            </tr>
        </DashTable>

        <TablePagination
            :page="paging.page"
            :page-size="paging.perPage"
            :total="paging.total"
            :pages="paging.pages"
            @update:page="(page: number) => load({ page }, list)"
            @update:page-size="
                (perPage: number) => load({ page: 1, perPage }, list)
            "
        />
    </div>
</template>
