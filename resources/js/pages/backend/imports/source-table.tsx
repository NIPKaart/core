import { index } from '@/actions/App/Http/Controllers/Admin/DatasetImportController';
import MunicipalDateTime from '@/components/municipal-date-time';
import { DataTablePagination } from '@/components/tables/data-paginate';
import { DataTable } from '@/components/tables/data-table';
import type { DataTableFeatures } from '@/components/tables/features';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { cn } from '@/lib/utils';
import { router } from '@inertiajs/react';
import type { ColumnDef } from '@tanstack/react-table';
import { ChevronRight, Search } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { sourcePage, type SourceFilters, type Sources } from './source-filter';
import SourceSheet from './source-sheet';
import { SOURCE_STATUSES, SourceStatus, SourceType, type SourceRow, type SourceStatusKey } from './source-status';

export type SourceSummary = Record<SourceStatusKey, number> & { total: number; processing: boolean };

type Props = { sources: Sources; summary: SourceSummary; countries: string[]; filters: SourceFilters };

/** Summary chips that filter the table; approval counts include sources awaiting re-approval. */
const chips = [
    { status: 'awaiting_approval', counts: ['awaiting_approval', 'reapproval'] },
    { status: 'awaiting_review', counts: ['awaiting_review'] },
    { status: 'overdue', counts: ['overdue'] },
    { status: 'intake_problem', counts: ['intake_problem'] },
    { status: 'live_stale', counts: ['live_stale'] },
] satisfies { status: SourceFilters['status']; counts: SourceStatusKey[] }[];

export default function SourceTable({ sources, summary, countries, filters: initial }: Props) {
    const { t, i18n } = useTranslation('backend/imports');
    const [filters, setFilters] = useState(initial);
    const { rows, pagination } = sourcePage(sources, filters);
    const [selectedId, setSelectedId] = useState<number | null>(filters.source ?? null);
    const selected = sources.data.find((source) => source.id === selectedId) ?? null;
    const filtered = filters.search !== '' || filters.status !== 'all' || filters.type !== 'all' || filters.country !== null;
    const timer = useRef<ReturnType<typeof setTimeout>>(undefined);
    useEffect(() => {
        const unsubscribe = router.on('before', (event) => {
            if (!event.detail.visit.async) clearTimeout(timer.current);
        });
        return () => {
            unsubscribe();
            clearTimeout(timer.current);
        };
    }, []);

    // Only URL synchronization waits for typing to settle.
    function visit(changes: Partial<SourceFilters>) {
        const next = { ...filters, source: null, page: 1, ...changes };
        setFilters(next);
        clearTimeout(timer.current);
        const { search, status, type, country, page } = next;
        const sync = () => {
            const options = {
                url: index.url({
                    query: {
                        search: search.trim() || undefined,
                        status: status === 'all' ? undefined : status,
                        type: type === 'all' ? undefined : type,
                        country: country ?? undefined,
                        page: page === 1 ? undefined : page,
                    },
                }),
                props: (props: Record<string, unknown>) => ({ ...props, filters: next }),
                preserveScroll: true,
                preserveState: true,
            };
            if (changes.search !== undefined) router.replace(options);
            else router.push(options);
        };
        if (changes.search !== undefined) timer.current = setTimeout(sync, 250);
        else sync();
    }

    const columns: ColumnDef<DataTableFeatures, SourceRow>[] = [
        {
            id: 'source',
            header: t('sources_table.source'),
            cell: ({ row: { original: source } }) => (
                <div className="max-w-md min-w-56 py-1 whitespace-normal">
                    <SourceType type={source.target_type} />
                    <button
                        type="button"
                        onClick={(event) => {
                            event.stopPropagation();
                            setSelectedId(source.id);
                        }}
                        className="block text-left font-medium hover:underline focus-visible:outline-2 focus-visible:outline-ring"
                    >
                        {source.name}
                    </button>
                </div>
            ),
        },
        {
            id: 'area',
            header: t('sources_table.area'),
            cell: ({ row: { original: source } }) => (
                <div className="min-w-40 text-sm">
                    <span className="block">
                        {source.municipality_name}
                        <span className="ml-1.5 text-xs text-muted-foreground tabular-nums">{source.municipality_code}</span>
                    </span>
                    <span className="block text-xs text-muted-foreground">
                        {[source.subdivision_name ?? source.subdivision, source.country].filter(Boolean).join(', ')}
                    </span>
                </div>
            ),
        },
        {
            id: 'status',
            header: t('status'),
            cell: ({ row: { original: source } }) => <SourceStatus source={source} />,
        },
        {
            id: 'locations',
            header: t('sources_table.locations'),
            cell: ({ row: { original: source } }) =>
                source.target_type === 'proposals' ? (
                    <span className="tabular-nums">
                        {source.last_proposal_source_count?.toLocaleString(i18n.language) ?? '—'}{' '}
                        <span className="text-muted-foreground">{t('sources_table.source_points')}</span>
                    </span>
                ) : source.last_published_retrieved_at ? (
                    <span className="tabular-nums">{source.visible_locations_count.toLocaleString(i18n.language)}</span>
                ) : (
                    <span className="flex">
                        <Badge variant="outline" className="font-normal whitespace-nowrap text-muted-foreground">
                            {t('sources_table.not_published')}
                        </Badge>
                    </span>
                ),
        },
        {
            id: 'delivery',
            header: t('sources_table.latest_delivery'),
            cell: ({ row: { original: source } }) => (
                <span className="text-sm text-muted-foreground">
                    {source.latest_delivery ? <MunicipalDateTime value={source.latest_delivery.created_at} /> : t('sources_table.none')}
                </span>
            ),
        },
        {
            id: 'licence',
            header: t('approval.fields.licence'),
            cell: ({ row: { original: source } }) => {
                const licence = (source.pending_description ?? source.description).licence;

                return <span className={cn('text-sm', !licence && 'text-destructive')}>{licence ?? t('approval.no_licence')}</span>;
            },
        },
        {
            id: 'open',
            header: () => <span className="sr-only">{t('sources_table.details')}</span>,
            cell: () => <ChevronRight className="ml-auto size-4 text-muted-foreground" aria-hidden="true" />,
        },
    ];

    return (
        <div className="min-w-0 space-y-4">
            <div className="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-5" role="group" aria-label={t('sources_table.summary')}>
                {chips.map((chip) => {
                    const count = chip.counts.reduce((total, status) => total + summary[status], 0);
                    const active = filters.status === chip.status;

                    return (
                        <button
                            key={chip.status}
                            type="button"
                            aria-pressed={active}
                            onClick={() => visit({ status: active ? 'all' : chip.status })}
                            className={cn(
                                'flex min-h-11 flex-col items-start rounded-lg border px-3 py-2 text-left transition-colors hover:bg-muted/50 focus-visible:outline-2 focus-visible:outline-ring',
                                active && 'border-primary bg-muted/60',
                                count === 0 && !active && 'text-muted-foreground',
                            )}
                        >
                            <span className="text-xl font-semibold tabular-nums">{count}</span>
                            <span className="text-xs">{t(`sources_table.chips.${chip.status}` as const)}</span>
                        </button>
                    );
                })}
            </div>
            <DataTable
                columns={columns}
                data={rows}
                enableSorting={false}
                onRowClick={(source) => setSelectedId(source.id)}
                emptyState={
                    <div className="space-y-2 px-4 py-6">
                        <p className="font-medium">{t(filtered ? 'sources_table.no_matches' : 'sources_table.empty')}</p>
                        <p className="text-sm text-muted-foreground">{t(filtered ? 'sources_table.no_matches_hint' : 'no_datasets')}</p>
                        {filtered && (
                            <Button variant="outline" size="sm" onClick={() => visit({ search: '', type: 'all', country: null, status: 'all' })}>
                                {t('clear_filters')}
                            </Button>
                        )}
                    </div>
                }
                toolbar={
                    <div className="flex flex-col gap-2 lg:flex-row lg:items-center">
                        <div className="relative w-full lg:max-w-sm">
                            <Search
                                className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground"
                                aria-hidden="true"
                            />
                            <Input
                                type="search"
                                className="pl-9"
                                maxLength={200}
                                value={filters.search}
                                placeholder={t('sources_table.search')}
                                aria-label={t('sources_table.search')}
                                onChange={(event) => visit({ search: event.target.value })}
                            />
                        </div>
                        <div className="flex w-full flex-col gap-2 sm:w-auto sm:flex-row">
                            <Select value={filters.type} onValueChange={(type) => visit({ type: type as SourceFilters['type'] })}>
                                <SelectTrigger aria-label={t('sources_table.type')} className="w-full sm:w-40">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">{t('sources_table.all_types')}</SelectItem>
                                    <SelectItem value="municipal">{t('sources_table.types.municipal')}</SelectItem>
                                    <SelectItem value="offstreet">{t('sources_table.types.offstreet')}</SelectItem>
                                    <SelectItem value="proposals">{t('sources_table.types.proposals')}</SelectItem>
                                </SelectContent>
                            </Select>
                            {countries.length > 1 && (
                                <Select
                                    value={filters.country ?? 'all'}
                                    onValueChange={(country) => visit({ country: country === 'all' ? null : country })}
                                >
                                    <SelectTrigger aria-label={t('sources_table.country')} className="w-full sm:w-36">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="all">{t('sources_table.all_countries')}</SelectItem>
                                        {countries.map((country) => (
                                            <SelectItem key={country} value={country}>
                                                {country}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            )}
                            <Select value={filters.status} onValueChange={(status) => visit({ status: status as SourceFilters['status'] })}>
                                <SelectTrigger aria-label={t('status')} className="w-full sm:w-52">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">{t('sources_table.all_statuses')}</SelectItem>
                                    <SelectItem value="attention">{t('sources_table.attention')}</SelectItem>
                                    {SOURCE_STATUSES.map((status) => (
                                        <SelectItem key={status} value={status}>
                                            {t(`sources_table.statuses.${status}` as const)}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                    </div>
                }
            />
            {pagination.total > 0 && <DataTablePagination pagination={pagination} onPageChange={(page) => visit({ page })} />}
            <SourceSheet source={selected} onClose={() => setSelectedId(null)} />
        </div>
    );
}
