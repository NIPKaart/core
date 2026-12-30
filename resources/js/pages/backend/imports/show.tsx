import { index, show, update } from '@/actions/App/Http/Controllers/Admin/DatasetImportController';
import InputError from '@/components/input-error';
import { useAerialImagery } from '@/components/map/aerial-imagery';
import type { MapStyle } from '@/components/map/map-display-controls';
import ZoomControl from '@/components/map/zoom-control';
import MunicipalDateTime from '@/components/municipal-date-time';
import { DataTable } from '@/components/tables/data-table';
import type { DataTableFeatures } from '@/components/tables/features';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { translateSourceValue } from '@/utils/translation';
import { Form, Head, Link, router } from '@inertiajs/react';
import type { ColumnDef } from '@tanstack/react-table';
import { geoJSON, latLngBounds } from 'leaflet';
import { ArrowLeft, ChevronLeft, ChevronRight, CircleCheck, ExternalLink, TriangleAlert } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { GeoJSON, MapContainer, ScaleControl, Tooltip, useMap } from 'react-leaflet';
import AutomaticPublicationNotice from './automatic-publication-notice';
import IdentityGroups, { type IdentityGroup } from './identity-groups';
import IdentitySuggestions, { type IdentitySuggestion } from './identity-suggestions';
import { useImportSearch } from './import-search';
import type { Dataset, Import } from './index';
import ReviewTiles from './review-map-tiles';
import { DeliveryOverview, IdentityReview, MapToolbar, PublishedNotice, ReviewMap, ReviewWorkspace, type MapPoint } from './review-workspace';
import SourceComparison, { MissingSourceNotice } from './source-comparison';
import { claimCapacity, claimTitle, isFacility, type Row } from './source-record';

export type { Claim, Row } from './source-record';

type Props = {
    times: Record<'fetched_at' | 'received_at' | 'validated_at' | 'staged_at' | 'published_at', string | null>;
    import: Import;
    dataset: Dataset;
    municipalityName: string;
    review: {
        snapshot?: {
            token: string;
            new: string[];
            hide: Record<string, string>;
            protected: string[];
            reasons: string[];
            can_confirm_exception: boolean;
        };
        observation_reference_required?: boolean;
        derivations: number;
        geometry_ids: string[];
        identity_count: number;
        identity_groups?: IdentityGroup[];
        identity_suggestions?: IdentitySuggestion[];
        map_points: MapPoint[];
        counts: Record<Row['status'], number>;
        blockers: string[];
        rows: Row[];
        token: string;
    };
    page: number;
    pages: number;
    total: number;
    filters: { q: string; filter: string };
};

export default function Show({ import: delivery, dataset, review, page, pages, total, filters, times }: Props) {
    const { t, i18n } = useTranslation('backend/imports');
    const search = useImportSearch(show.url(delivery.id), 'q', '', { filter: filters.filter });
    const [view, setView] = useState<'overview' | 'workspace' | 'table'>('overview');
    const [checked, setChecked] = useState<{ token: string; ids: string[] }>({ token: review.token, ids: [] });
    const reviewedIds = checked.token === review.token ? checked.ids : [];
    const completed = review.geometry_ids.filter((id) => reviewedIds.includes(id)).length;
    const allGeometryChecked = completed === review.geometry_ids.length;
    const pending = delivery.state === 'pending' && !delivery.superseded;
    const remainingGeometry = review.geometry_ids.length - completed;
    const remainingTasks = remainingGeometry + review.identity_count;
    const nextTask = remainingGeometry > 0 ? 'geometry' : review.identity_count > 0 ? 'identity' : 'changes';
    const deliveryDate = new Date(delivery.retrieved_at).toLocaleDateString(i18n.language, {
        day: 'numeric',
        month: 'short',
    });
    const recordCount = Object.values(review.counts).reduce((sum, count) => sum + count, 0);
    const startReview = (filter: string, q = '') => {
        setView('workspace');
        if (filter === filters.filter && q === filters.q) return;
        router.get(
            show.url(delivery.id),
            { filter, q },
            { preserveState: true, preserveScroll: true, onStart: () => setLoadingReview(true), onFinish: () => setLoadingReview(false) },
        );
    };
    const [loadingReview, setLoadingReview] = useState(false);
    const [decisionOpen, setDecisionOpen] = useState(false);
    const [confirmedSnapshot, setConfirmedSnapshot] = useState<string | null>(null);
    const snapshot = review.snapshot;
    const canConfirm = snapshot && (snapshot.reasons.length === 0 || snapshot.can_confirm_exception);
    const useSnapshot = canConfirm && snapshot.token === confirmedSnapshot;
    const confirmException = useSnapshot && snapshot.can_confirm_exception;
    const reasonLabel = confirmException ? t('snapshot.reason') : t('reason');
    const hide = Object.values(snapshot?.hide ?? {});
    const [showComparisonMap, setShowComparisonMap] = useState(false);
    const [geometryReviewedForToken, setGeometryReviewedForToken] = useState<string | null>(null);
    const [selectedRecord, setSelectedRecord] = useState<Row | null>(null);
    const selectedIndex = review.rows.findIndex((row) => row.external_id === selectedRecord?.external_id && row.status === selectedRecord?.status);
    const recordTrigger = useRef<HTMLElement | null>(null);
    const facilities = dataset.target_type === 'offstreet';
    const columns: ColumnDef<DataTableFeatures, Row>[] = [
        {
            id: 'street',
            header: t(facilities ? 'fields.name' : 'fields.street'),
            cell: ({ row: { original: row } }) => (
                <div className="min-w-40 py-1">
                    <span className="font-medium">
                        {claimTitle(row.after) ?? claimTitle(row.before) ?? t(facilities ? 'unknown_name' : 'unknown_street')}
                    </span>
                    <span className="mt-1 block text-xs text-muted-foreground">{row.external_id}</span>
                </div>
            ),
        },
        // Facility capacity changes during the day and is an observation, so the catalog review has no capacity column.
        ...(dataset.target_type === 'offstreet'
            ? []
            : ([
                  {
                      id: 'capacity',
                      accessorFn: (row) => claimCapacity(row.after ?? row.before),
                      header: t('capacity'),
                      cell: ({ getValue }) => getValue<number | null>() ?? t('unknown'),
                  },
              ] satisfies ColumnDef<DataTableFeatures, Row>[])),
        {
            accessorKey: 'status',
            header: t('status'),
            cell: ({ row }) => (
                <div className="max-w-64 space-y-1">
                    <Badge variant={row.original.status === 'conflict' ? 'destructive' : 'outline'}>
                        {t(`counts.${row.original.status}` as const)}
                    </Badge>
                    {row.original.fields.length > 0 && (
                        <p className="text-xs text-muted-foreground">
                            {row.original.fields
                                .map((field) => translateSourceValue('backend/imports', `fields.${field}`, { defaultValue: field }))
                                .join(', ')}
                        </p>
                    )}
                </div>
            ),
        },
        ...(review.rows.some((row) => row.identity)
            ? ([
                  {
                      id: 'identity',
                      header: t('identity.title'),
                      cell: ({ row: { original: row } }) =>
                          row.identity ? (
                              <div className="space-y-2">
                                  <Badge variant={row.identity.method === 'review' ? 'destructive' : 'outline'}>
                                      {t(`identity.methods.${row.identity.method}` as 'identity.methods.new')}
                                  </Badge>
                                  {row.identity.decision && <p className="max-w-64 text-sm text-muted-foreground">{row.identity.decision.reason}</p>}
                                  {delivery.state === 'pending' && !delivery.superseded && (
                                      <Dialog>
                                          <DialogTrigger asChild>
                                              <Button variant="outline" size="sm">
                                                  {t('identity.review')}
                                              </Button>
                                          </DialogTrigger>
                                          <DialogContent className="max-h-[90dvh] overflow-y-auto">
                                              <DialogHeader>
                                                  <DialogTitle>
                                                      {t('identity.review')} · {claimTitle(row.after)}
                                                  </DialogTitle>
                                                  <DialogDescription>{t('identity.hint')}</DialogDescription>
                                              </DialogHeader>
                                              <IdentityReview row={row} delivery={delivery} token={review.token} />
                                          </DialogContent>
                                      </Dialog>
                                  )}
                              </div>
                          ) : (
                              '—'
                          ),
                  },
              ] satisfies ColumnDef<DataTableFeatures, Row>[])
            : []),
        {
            id: 'geometry',
            header: t('fields.geometry'),
            accessorFn: (row) => (row.geometry_derivation ? t('geometry_review') : ''),
            cell: ({ row }) =>
                row.original.geometry_derivation ? (
                    <Badge variant="outline" className="border-amber-300 text-amber-800 dark:border-amber-800 dark:text-amber-300">
                        <TriangleAlert aria-hidden="true" />
                        {t(delivery.state === 'pending' && row.original.geometry_review_required ? 'geometry_review' : 'derived')}
                    </Badge>
                ) : (
                    '—'
                ),
        },
    ];
    return (
        <AppLayout
            breadcrumbs={[
                { title: t('title'), href: index() },
                { title: dataset.name, href: index({ query: { tab: 'deliveries', dataset: dataset.id } }) },
                { title: t('breadcrumb_delivery', { date: deliveryDate }), href: show(delivery.id) },
            ]}
        >
            <Head title={`${t('review')} · ${dataset.name}`} />
            <div
                className={
                    view === 'table'
                        ? 'flex w-full min-w-0 flex-col gap-6 px-4 py-6 sm:px-6'
                        : 'flex h-[calc(100svh-4rem)] min-h-0 min-w-0 flex-col overflow-hidden md:h-[calc(100svh-5rem)] md:group-has-data-[collapsible=icon]/sidebar-wrapper:h-[calc(100svh-4rem)]'
                }
            >
                {view === 'table' && facilities && review.observation_reference_required && (
                    <p role="status" className="rounded-lg border bg-muted p-4 text-sm">
                        {t('identity.observation_reference')}
                    </p>
                )}
                <header className={view === 'table' ? 'space-y-4' : 'shrink-0 border-b bg-background px-4 py-3'}>
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <div className="min-w-0 flex-1 space-y-1">
                            <div className="flex flex-wrap items-center gap-3">
                                {/* Breadcrumbs hide the parent below md, so phones keep a way back to the history. */}
                                <Button asChild variant="outline" size="icon" className="size-9 md:hidden">
                                    <Link aria-label={t('back_to_history')} href={index({ query: { tab: 'deliveries', dataset: dataset.id } })}>
                                        <ArrowLeft className="size-4" aria-hidden="true" />
                                    </Link>
                                </Button>
                                <h1 className={view === 'table' ? 'text-2xl font-semibold tracking-tight' : 'text-sm font-semibold tracking-tight'}>
                                    {t('review')}
                                </h1>
                                <Badge
                                    className={view === 'table' ? undefined : 'hidden sm:inline-flex'}
                                    variant={delivery.state === 'pending' ? 'secondary' : 'outline'}
                                >
                                    {delivery.publication_method === 'automatic' && delivery.state === 'published'
                                        ? t('automatic.published')
                                        : t(`states.${delivery.superseded ? 'superseded' : delivery.state}` as const)}
                                </Badge>
                            </div>
                            {/* The breadcrumb names the source from md up; phones keep it under the heading. */}
                            <p className="truncate text-xs text-muted-foreground md:hidden">{dataset.name}</p>
                            <p className={view === 'table' ? 'text-sm text-muted-foreground' : 'sr-only'}>
                                {t('retrieved')} <MunicipalDateTime value={delivery.retrieved_at} />
                            </p>
                        </div>
                        <nav aria-label={t('workspace.view')} className="flex gap-0.5 rounded-[10px] bg-muted p-[3px]">
                            {(
                                [
                                    ['overview', t('workspace.overview'), null, () => setView('overview')],
                                    [
                                        'workspace',
                                        t('workspace.review_tab'),
                                        pending ? remainingTasks : null,
                                        () => view !== 'workspace' && startReview(nextTask),
                                    ],
                                    [
                                        'table',
                                        t('all_records'),
                                        recordCount,
                                        () => {
                                            search.clear();
                                            setView('table');
                                            router.get(show.url(delivery.id), { filter: 'all' }, { preserveState: true, preserveScroll: true });
                                        },
                                    ],
                                ] as const
                            ).map(([name, label, count, open]) => (
                                <Button
                                    key={name}
                                    variant="ghost"
                                    size="sm"
                                    aria-pressed={view === name}
                                    onClick={open}
                                    className="h-[30px] gap-1.5 rounded-lg px-3 text-muted-foreground hover:bg-background/60 aria-pressed:bg-background aria-pressed:text-foreground aria-pressed:shadow-xs"
                                >
                                    {label}
                                    {!!count && (
                                        <span className="text-xs text-muted-foreground tabular-nums">{count.toLocaleString(i18n.language)}</span>
                                    )}
                                </Button>
                            ))}
                        </nav>
                        <div className="flex flex-wrap items-center gap-3">
                            {pending && !!review.identity_groups?.length && (
                                <IdentityGroups key={review.token} deliveryId={delivery.id} token={review.token} groups={review.identity_groups} />
                            )}
                            {pending && !!review.identity_suggestions?.length && (
                                <IdentitySuggestions
                                    key={review.token}
                                    deliveryId={delivery.id}
                                    token={review.token}
                                    suggestions={review.identity_suggestions}
                                />
                            )}
                            {pending && remainingGeometry > 0 && (
                                <span className="hidden text-sm text-muted-foreground lg:inline">
                                    {t('workspace.geometry_remaining', { count: remainingGeometry })}
                                </span>
                            )}
                            {pending && remainingTasks === 0 && review.blockers.length === 0 && (
                                <span className="hidden items-center gap-1.5 text-sm font-medium text-green-700 lg:inline-flex dark:text-green-400">
                                    <CircleCheck className="size-4" aria-hidden />
                                    {t('workspace.ready')}
                                </span>
                            )}
                            {delivery.state === 'pending' && !delivery.superseded && (
                                <Dialog
                                    open={decisionOpen}
                                    onOpenChange={(open) => {
                                        setDecisionOpen(open);
                                        if (!open) setConfirmedSnapshot(null);
                                    }}
                                >
                                    <DialogTrigger asChild>
                                        <Button variant={review.blockers.length || remainingGeometry > 0 ? 'outline' : 'default'}>
                                            {t('make_decision')}
                                        </Button>
                                    </DialogTrigger>
                                    <DialogContent className="max-h-[90dvh] overflow-y-auto sm:max-w-xl">
                                        <DialogHeader>
                                            <DialogTitle>{t('decision')}</DialogTitle>
                                            <DialogDescription>{t('decision_hint')}</DialogDescription>
                                        </DialogHeader>
                                        <div className="space-y-3 border-y py-4 text-sm">
                                            <p>{t('workspace.geometry_progress', { completed, total: review.derivations })}</p>
                                            <p>{t('workspace.identity_remaining', { count: review.identity_count })}</p>
                                            <p className="text-muted-foreground">
                                                {t('retrieved')} <MunicipalDateTime value={delivery.retrieved_at} />
                                            </p>
                                        </div>
                                        <div className="mb-5">
                                            <details className="text-sm text-muted-foreground">
                                                <summary className="w-fit cursor-pointer font-medium">{t('review_guidance')}</summary>
                                                <div className="mt-2 max-w-3xl space-y-2 leading-relaxed">
                                                    <p>{t('restrictions')}</p>
                                                    <p>{t('missing_note')}</p>
                                                </div>
                                            </details>
                                        </div>
                                        {!useSnapshot && delivery.state === 'pending' && review.blockers.length > 0 && (
                                            <ul
                                                role="alert"
                                                className="mb-4 space-y-1 rounded-lg border border-destructive/40 bg-destructive/5 p-3 text-sm text-destructive dark:text-red-300"
                                            >
                                                {review.blockers.map((message) => (
                                                    <li key={message}>{message}</li>
                                                ))}
                                            </ul>
                                        )}

                                        <Form
                                            key={review.token}
                                            {...update.form(delivery.id)}
                                            options={{ preserveScroll: 'errors' }}
                                            onSuccess={() => {
                                                setDecisionOpen(false);
                                                setConfirmedSnapshot(null);
                                            }}
                                            className="flex max-w-2xl flex-col gap-4"
                                        >
                                            {({ errors, processing }) => (
                                                <>
                                                    <input type="hidden" name="review_token" value={review.token} />
                                                    {snapshot && (snapshot.new.length > 0 || hide.length > 0 || snapshot.protected.length > 0) && (
                                                        <section className="space-y-2 rounded-lg border p-4 text-sm">
                                                            <h3 className="font-semibold">{t('snapshot.title')}</h3>
                                                            <p>
                                                                {t('snapshot.summary', {
                                                                    extra: snapshot.new.length,
                                                                    total: review.counts.new + snapshot.new.length,
                                                                    hidden: hide.length,
                                                                })}
                                                            </p>
                                                            {(['new', 'hide', 'protected'] as const).map((field) => {
                                                                const ids = field === 'hide' ? hide : snapshot[field];
                                                                return (
                                                                    ids.length > 0 && (
                                                                        <details key={field}>
                                                                            <summary className="cursor-pointer">
                                                                                {t(`snapshot.${field}`)} ({ids.length})
                                                                            </summary>
                                                                            <p className="max-h-32 overflow-auto break-all text-muted-foreground">
                                                                                {ids.join(', ')}
                                                                            </p>
                                                                        </details>
                                                                    )
                                                                );
                                                            })}
                                                            {snapshot.reasons.length > 0 && (
                                                                <ul className="list-inside list-disc">
                                                                    {snapshot.reasons.map((reason) => (
                                                                        <li key={reason}>
                                                                            {reason === 'persistent_missing'
                                                                                ? t('snapshot.persistent_missing')
                                                                                : t(
                                                                                      `automatic.reasons.${reason}` as 'automatic.reasons.first_publication',
                                                                                      { defaultValue: t('automatic.review_required') },
                                                                                  )}
                                                                        </li>
                                                                    ))}
                                                                </ul>
                                                            )}
                                                            {canConfirm && (
                                                                <Label className="flex items-start gap-3 pt-2 leading-relaxed">
                                                                    <Checkbox
                                                                        checked={useSnapshot}
                                                                        onCheckedChange={(checked) =>
                                                                            setConfirmedSnapshot(checked === true ? snapshot.token : null)
                                                                        }
                                                                    />
                                                                    {snapshot.can_confirm_exception ? t('snapshot.exception') : t('snapshot.confirm')}
                                                                </Label>
                                                            )}
                                                            {useSnapshot && <input type="hidden" name="snapshot_token" value={snapshot.token} />}
                                                        </section>
                                                    )}
                                                    <div className="space-y-2">
                                                        <Label htmlFor="reason">{reasonLabel}</Label>
                                                        <Textarea
                                                            className="mt-3"
                                                            aria-label={reasonLabel}
                                                            id="reason"
                                                            name="reason"
                                                            maxLength={2000}
                                                            rows={3}
                                                            placeholder={
                                                                confirmException ? t('snapshot.reason_placeholder') : t('reason_placeholder')
                                                            }
                                                            aria-required={!!confirmException}
                                                            aria-invalid={!!errors.reason}
                                                            aria-describedby={errors.reason ? 'reason-error' : undefined}
                                                        />
                                                    </div>
                                                    {review.derivations > 0 && (
                                                        <Label className="flex items-start gap-3 rounded-lg border bg-background p-4 leading-relaxed">
                                                            <Checkbox
                                                                name="geometry_reviewed"
                                                                checked={allGeometryChecked && geometryReviewedForToken === review.token}
                                                                disabled={!allGeometryChecked}
                                                                onCheckedChange={(checked) =>
                                                                    setGeometryReviewedForToken(checked === true ? review.token : null)
                                                                }
                                                                value="1"
                                                                aria-invalid={!!errors.geometry_reviewed}
                                                                aria-describedby={errors.geometry_reviewed ? 'geometry_reviewed-error' : undefined}
                                                                className="mt-1 shrink-0"
                                                            />
                                                            <span>
                                                                {t('geometry_confirm', { count: review.derivations })}
                                                                {!allGeometryChecked && (
                                                                    <span className="mt-2 block text-xs text-muted-foreground">
                                                                        {t('workspace.check_before_publish')}
                                                                    </span>
                                                                )}
                                                            </span>
                                                        </Label>
                                                    )}
                                                    {Object.entries(errors).map(([field, message]) => (
                                                        <InputError key={field} id={`${field}-error`} message={message} />
                                                    ))}
                                                    <div className="flex flex-wrap gap-3">
                                                        <Button
                                                            type="submit"
                                                            name="decision"
                                                            value={
                                                                confirmException
                                                                    ? 'publish_snapshot_exception'
                                                                    : useSnapshot
                                                                      ? 'publish_snapshot'
                                                                      : 'publish'
                                                            }
                                                            disabled={
                                                                processing ||
                                                                (!useSnapshot && review.blockers.length > 0) ||
                                                                (review.derivations > 0 &&
                                                                    (!allGeometryChecked || geometryReviewedForToken !== review.token))
                                                            }
                                                        >
                                                            {processing
                                                                ? t('saving')
                                                                : confirmException
                                                                  ? t('snapshot.publish_exception')
                                                                  : useSnapshot
                                                                    ? t('snapshot.publish')
                                                                    : t('publish')}
                                                        </Button>
                                                        <Button type="submit" name="decision" value="reject" variant="outline" disabled={processing}>
                                                            {t('reject')}
                                                        </Button>
                                                    </div>
                                                </>
                                            )}
                                        </Form>
                                    </DialogContent>
                                </Dialog>
                            )}
                        </div>
                    </div>
                </header>
                {view === 'table' && <PublishedNotice delivery={delivery} />}
                {view === 'table' &&
                    delivery.state === 'pending' &&
                    !delivery.superseded &&
                    delivery.publication_checks?.reasons.includes('late_delivery') && (
                        <p
                            role="status"
                            className="flex items-start gap-3 rounded-lg border border-amber-300 bg-amber-50/60 px-4 py-3 text-sm dark:border-amber-800 dark:bg-amber-950/20"
                        >
                            <TriangleAlert className="size-4 shrink-0 text-amber-600" aria-hidden="true" />
                            {t('automatic.reasons.late_delivery')}
                        </p>
                    )}
                {(view === 'overview' || (view === 'workspace' && loadingReview)) && (
                    <DeliveryOverview
                        loading={loadingReview}
                        delivery={delivery}
                        counts={review.counts}
                        points={review.map_points}
                        derivations={review.derivations}
                        identities={review.identity_count}
                        completed={completed}
                        onStart={startReview}
                        onSelect={(id) => startReview('all', id)}
                    />
                )}
                {view === 'table' && (
                    <>
                        <details className="text-sm text-muted-foreground">
                            <summary className="cursor-pointer">{t('review_guidance')}</summary>
                            <div className="mt-3">
                                <AutomaticPublicationNotice delivery={delivery} />
                            </div>
                        </details>
                        {delivery.superseded ? (
                            <section role="status" className="rounded-xl border bg-muted/30 p-5">
                                <h2 className="font-semibold">{t('superseded_title')}</h2>
                                <p className="mt-1 text-sm text-muted-foreground">{t('superseded_hint')}</p>
                            </section>
                        ) : delivery.state === 'pending' && review.blockers.length > 0 ? (
                            <section role="alert" className="rounded-xl border border-destructive/30 bg-destructive/5 p-5">
                                <h2 className="font-semibold">{t('publication_blocked')}</h2>
                                <ul className="mt-2 list-inside list-disc space-y-1 text-sm">
                                    {review.blockers.map((message) => (
                                        <li key={message}>{message}</li>
                                    ))}
                                </ul>
                            </section>
                        ) : null}
                        {delivery.state !== 'pending' && <p className="text-sm text-muted-foreground">{t('current_comparison')}</p>}
                        {delivery.review_reason && (
                            <section className="space-y-2 rounded-xl border bg-muted/20 p-5">
                                <h2 className="font-semibold">{t('decision_reason')}</h2>
                                {delivery.reviewed_at && (
                                    <p className="text-sm text-muted-foreground">
                                        <MunicipalDateTime value={delivery.reviewed_at} />
                                    </p>
                                )}
                                <p className="text-sm whitespace-pre-wrap">{delivery.review_reason}</p>
                            </section>
                        )}
                    </>
                )}
                {view === 'workspace' && !loadingReview && (
                    <ReviewWorkspace
                        progress={{ completed, total: review.geometry_ids.length }}
                        rows={review.rows}
                        delivery={delivery}
                        token={review.token}
                        filter={filters.filter}
                        reviewedIds={reviewedIds}
                        onReviewed={(id) =>
                            setChecked((previous) => ({
                                token: review.token,
                                ids: [...new Set([...(previous.token === review.token ? previous.ids : []), id])],
                            }))
                        }
                        onFinish={() => setView('overview')}
                        page={page}
                        pages={pages}
                        total={total}
                        query={filters.q}
                    />
                )}
                {view === 'table' && (
                    <div>
                        <div className="min-w-0 space-y-4">
                            <section id="records" aria-labelledby="records-heading" className="min-w-0 scroll-mt-6">
                                <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
                                    <div>
                                        <h2 id="records-heading" className="text-lg font-semibold">
                                            {t('navigation.locations')}
                                        </h2>
                                        <p className="mt-1 flex flex-wrap gap-x-3 gap-y-1 text-sm text-muted-foreground">
                                            {(['new', 'changed', 'missing', 'conflict', 'unchanged'] as const)
                                                .map((kind) => [kind, review.counts[kind]] as const)
                                                .filter(([, count]) => count > 0)
                                                .map(([kind, count]) => (
                                                    <span key={kind}>
                                                        <span className="font-medium text-foreground tabular-nums">
                                                            {count.toLocaleString(i18n.language)}
                                                        </span>{' '}
                                                        {t(`counts.${kind}` as const)}
                                                    </span>
                                                ))}
                                        </p>
                                    </div>
                                </div>
                                <div className="mb-4 flex flex-wrap items-center gap-2">
                                    {search.field(t('search_records'), 'relative min-w-0 basis-full sm:max-w-md sm:flex-1 sm:basis-auto')}
                                    <Select value={filters.filter} onValueChange={(filter) => search.visit({ filter })}>
                                        <SelectTrigger aria-label={t('filter_records')} className="w-full min-w-0 flex-1 sm:w-52 sm:flex-none">
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="changes">{t('changes_only')}</SelectItem>
                                            <SelectItem value="all">{t('all_records')}</SelectItem>
                                            {!facilities && (
                                                <SelectItem value="geometry">
                                                    {t('geometry_review')} ({review.derivations})
                                                </SelectItem>
                                            )}
                                            <SelectItem value="identity">
                                                {t('workspace.identity_tasks')} ({review.identity_count})
                                            </SelectItem>
                                            {(Object.entries(review.counts) as [Row['status'], number][]).map(([status, count]) => (
                                                <SelectItem key={status} value={status}>
                                                    {t(`counts.${status}` as const)} ({count})
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                    {!facilities && (
                                        <Button
                                            variant="outline"
                                            aria-expanded={showComparisonMap}
                                            onClick={() => setShowComparisonMap(!showComparisonMap)}
                                        >
                                            {t(showComparisonMap ? 'hide_map' : 'compare_on_map')}
                                        </Button>
                                    )}
                                </div>
                                {showComparisonMap && !facilities && <ChangesMap rows={review.rows} onSelect={setSelectedRecord} />}
                                <DataTable
                                    key={`${delivery.id}-${page}`}
                                    columns={
                                        review.rows.some((row) => row.geometry_derivation)
                                            ? columns
                                            : columns.filter((column) => column.id !== 'geometry')
                                    }
                                    enableSorting={false}
                                    toolbar={null}
                                    emptyState={
                                        <div className="space-y-3 px-4 py-6">
                                            <p className="font-medium">
                                                {t(filters.filter === 'changes' && !filters.q ? 'no_changes_title' : 'no_matching_records')}
                                            </p>
                                            <p className="mx-auto max-w-lg text-sm text-muted-foreground">
                                                {t(filters.filter === 'changes' && !filters.q ? 'no_changes' : 'try_other_filter')}
                                            </p>
                                            <Button asChild variant="outline" size="sm">
                                                <Link href={show(delivery.id, { query: { filter: 'all' } })} preserveScroll>
                                                    {t('all_records')}
                                                </Link>
                                            </Button>
                                        </div>
                                    }
                                    data={review.rows}
                                    onRowClick={(row) => {
                                        recordTrigger.current = document.activeElement as HTMLElement;
                                        setSelectedRecord(row);
                                    }}
                                />
                                <Dialog
                                    open={selectedRecord !== null}
                                    onOpenChange={(open) => {
                                        if (!open) setSelectedRecord(null);
                                    }}
                                >
                                    <DialogContent
                                        className="max-h-[92dvh] gap-0 overflow-hidden p-0 sm:max-w-[min(64rem,calc(100%-2rem))]"
                                        onCloseAutoFocus={(event) => {
                                            event.preventDefault();
                                            recordTrigger.current?.focus();
                                        }}
                                    >
                                        {selectedRecord && (
                                            <>
                                                <div
                                                    key={selectedRecord.external_id}
                                                    className="max-h-[calc(92dvh-4.5rem)] overflow-y-auto p-4 sm:p-6"
                                                >
                                                    <RecordDetails key={selectedRecord.external_id} row={selectedRecord} />
                                                </div>
                                                <div className="flex items-center justify-between gap-2 border-t bg-muted/20 px-4 py-3 sm:px-6">
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        disabled={selectedIndex <= 0}
                                                        onClick={() => setSelectedRecord(review.rows[selectedIndex - 1])}
                                                    >
                                                        <ChevronLeft aria-hidden="true" />
                                                        {t('previous')}
                                                    </Button>
                                                    <span className="text-center text-xs text-muted-foreground">
                                                        {t('record_position', { position: selectedIndex + 1, total: review.rows.length })}
                                                    </span>
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        disabled={selectedIndex >= review.rows.length - 1}
                                                        onClick={() => setSelectedRecord(review.rows[selectedIndex + 1])}
                                                    >
                                                        {t('next')}
                                                        <ChevronRight aria-hidden="true" />
                                                    </Button>
                                                </div>
                                            </>
                                        )}
                                    </DialogContent>
                                </Dialog>
                            </section>
                            {pages > 1 && (
                                <nav className="flex items-center justify-between gap-4" aria-label={t('pages')}>
                                    <Button asChild={page > 1} variant="outline" disabled={page <= 1}>
                                        {page > 1 ? (
                                            <Link href={show(delivery.id, { query: { ...filters, page: page - 1 } })} preserveState>
                                                {t('previous')}
                                            </Link>
                                        ) : (
                                            t('previous')
                                        )}
                                    </Button>
                                    <span>
                                        {page} / {pages}
                                    </span>
                                    <Button asChild={page < pages} variant="outline" disabled={page >= pages}>
                                        {page < pages ? (
                                            <Link href={show(delivery.id, { query: { ...filters, page: page + 1 } })} preserveState>
                                                {t('next')}
                                            </Link>
                                        ) : (
                                            t('next')
                                        )}
                                    </Button>
                                </nav>
                            )}
                        </div>
                    </div>
                )}
                {view === 'table' && (
                    <details className="text-sm text-muted-foreground">
                        <summary className="w-fit cursor-pointer hover:text-foreground">{t('timeline')}</summary>
                        <p className="mt-2 text-sm text-muted-foreground">{t('timeline_note')}</p>
                        <dl className="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                            {(Object.keys(times) as (keyof Props['times'])[]).map((key) => (
                                <div key={key}>
                                    <dt className="text-xs text-muted-foreground">{t(`times.${key}` as const)}</dt>
                                    <dd className="mt-1 text-sm">{times[key] ? <MunicipalDateTime value={times[key]} /> : t('unknown')}</dd>
                                </div>
                            ))}
                        </dl>
                    </details>
                )}
            </div>
        </AppLayout>
    );
}

function RecordDetails({ row }: { row: Row }) {
    const { t } = useTranslation('backend/imports');
    const mapSource = row.after ?? row.before;
    const hasMap = Boolean(row.point && mapSource);
    const [activeTab, setActiveTab] = useState(
        hasMap && (row.geometry_review_required || row.fields.includes('geometry') || row.status === 'new' || row.status === 'missing')
            ? 'map'
            : 'source',
    );
    return (
        <div className="space-y-5">
            <DialogHeader className="pr-7 text-left">
                <DialogTitle>
                    {claimTitle(row.after) ?? claimTitle(row.before) ?? t(isFacility(mapSource) ? 'unknown_name' : 'unknown_street')}
                </DialogTitle>
                <DialogDescription className="break-all">
                    {row.external_id} · {t(`counts.${row.status}` as const)}
                </DialogDescription>
            </DialogHeader>
            <MissingSourceNotice row={row} />
            <Tabs value={activeTab} onValueChange={setActiveTab} className="gap-4">
                <TabsList>
                    <TabsTrigger value="map" disabled={!hasMap}>
                        {t('map_tab')}
                    </TabsTrigger>
                    <TabsTrigger value="source">{t('source_tab')}</TabsTrigger>
                </TabsList>
                <TabsContent value="map" className="space-y-4">
                    {row.point && mapSource && (
                        <>
                            <ReviewMap row={row} candidateId={row.identity?.facility_id ?? ''} />
                            <div className="flex flex-wrap items-center justify-between gap-3">
                                <Button asChild variant="outline" size="sm">
                                    <a
                                        href={`https://www.google.com/maps?q=&layer=c&cbll=${row.point.latitude},${row.point.longitude}`}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                    >
                                        {t('open_street_view')}
                                        <ExternalLink aria-hidden="true" />
                                    </a>
                                </Button>
                            </div>
                            {row.geometry_derivation && (
                                <div className="flex items-start gap-3 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm dark:border-amber-800 dark:bg-amber-950/30">
                                    <TriangleAlert className="mt-0.5 size-4 shrink-0 text-amber-700 dark:text-amber-400" aria-hidden="true" />
                                    <div className="min-w-0 space-y-1">
                                        <p className="font-medium">{t('geometry_review')}</p>
                                        <p className="leading-relaxed">{t('geometry_help')}</p>
                                        <p className="text-xs break-words text-muted-foreground">{row.geometry_derivation.reason}</p>
                                    </div>
                                </div>
                            )}
                        </>
                    )}
                </TabsContent>
                <TabsContent value="source" className="space-y-4 text-sm">
                    {row.geometry_derivation && (
                        <div className="rounded-lg border bg-background p-4">
                            <p className="font-medium">{t('derived')}</p>
                            <p className="text-sm">{t('derived_note')}</p>
                            <details className="mt-2">
                                <summary className="cursor-pointer">{t('derivation_details')}</summary>
                                <pre className="mt-2 max-h-80 overflow-auto text-xs break-all whitespace-pre-wrap">
                                    {JSON.stringify(row.geometry_derivation, null, 2)}
                                </pre>
                            </details>
                        </div>
                    )}
                    {row.fields.length > 0 && (
                        <p className="mt-2">
                            {t('changed_fields')}:{' '}
                            {row.fields
                                .map((field) => translateSourceValue('backend/imports', `fields.${field}`, { defaultValue: field }))
                                .join(', ')}
                        </p>
                    )}
                    {row.conflicts.length > 0 && (
                        <p className="mt-2 text-destructive">
                            {t('protected_fields')}:{' '}
                            {row.conflicts
                                .map((field) => translateSourceValue('backend/imports', `fields.${field}`, { defaultValue: field }))
                                .join(', ')}
                        </p>
                    )}
                    <SourceComparison row={row} onShowMap={() => setActiveTab('map')} />
                    <details className="rounded-lg border p-4">
                        <summary className="cursor-pointer text-muted-foreground">{t('technical_details')}</summary>
                        <div className="mt-3 grid gap-4 sm:grid-cols-2">
                            {(['before', 'after'] as const)
                                .filter((side) => row[side])
                                .map((side) => (
                                    <div key={side}>
                                        <h3 className="mb-2 font-medium">{t(side)}</h3>
                                        <pre className="max-h-64 overflow-auto rounded bg-muted p-3 text-xs break-all whitespace-pre-wrap">
                                            {JSON.stringify(row[side], null, 2)}
                                        </pre>
                                    </div>
                                ))}
                        </div>
                        {row.previous_geometry_derivation && (
                            <details className="mt-3">
                                <summary className="cursor-pointer">{t('previous_derivation')}</summary>
                                <pre className="mt-2 max-h-80 overflow-auto text-xs break-all whitespace-pre-wrap">
                                    {JSON.stringify(row.previous_geometry_derivation, null, 2)}
                                </pre>
                            </details>
                        )}
                        {row.current && (
                            <details className="mt-3">
                                <summary className="cursor-pointer">{t('current')}</summary>
                                <pre className="mt-2 overflow-auto text-xs break-all whitespace-pre-wrap">{JSON.stringify(row.current, null, 2)}</pre>
                            </details>
                        )}
                    </details>
                </TabsContent>
            </Tabs>
        </div>
    );
}

export function ChangesMap({ rows, onSelect }: { rows: Row[]; onSelect: (row: Row) => void }) {
    const { t } = useTranslation('backend/imports');
    const changes = useMemo(() => rows.filter((row) => (row.after ?? row.before)?.geometry), [rows]);
    const [style, setStyle] = useState<MapStyle>('streets');
    const [fit, setFit] = useState(0);
    const imagery = useAerialImagery();
    if (changes.length === 0) {
        return (
            <p role="status" className="mb-4 rounded-md border p-4 text-sm text-muted-foreground">
                {t('no_map_locations')}
            </p>
        );
    }

    return (
        <section className="mb-5 overflow-hidden rounded-xl border" aria-label={t('changes_map')}>
            <div className="space-y-2 p-4">
                <div className="flex flex-wrap gap-x-5 gap-y-2 text-sm">
                    {Array.from(new Set(changes.map((row) => row.status))).map((status) => (
                        <span key={status} className="inline-flex items-center gap-2">
                            <span
                                className="size-3 rounded-sm border-2"
                                style={{ borderColor: changeColor(status), borderStyle: status === 'missing' ? 'dashed' : 'solid' }}
                                aria-hidden="true"
                            />
                            {t(`counts.${status}` as const)}
                        </span>
                    ))}
                </div>
            </div>
            <div className="relative isolate">
                <MapToolbar style={style} onStyleChange={setStyle} imagery={imagery} onFit={() => setFit((value) => value + 1)} />
                <MapContainer
                    center={[52.37, 4.9]}
                    zoom={13}
                    scrollWheelZoom={false}
                    zoomControl={false}
                    className="parking-discovery-map relative z-0 h-72 w-full sm:h-96"
                >
                    <ReviewTiles style={style} aerial={imagery.layer} />
                    <ZoomControl position="bottomright" />
                    <ScaleControl position="bottomleft" imperial={false} />
                    <ChangesMapBounds rows={changes} fit={fit} />
                    {changes.map((row) => (
                        <GeoJSON
                            key={`${row.status}:${row.external_id}`}
                            data={(row.after ?? row.before)!.geometry}
                            style={{
                                color: changeColor(row.status),
                                weight: 3,
                                fillOpacity: 0.25,
                                dashArray: row.status === 'missing' ? '6 5' : undefined,
                            }}
                            eventHandlers={{ click: () => onSelect(row) }}
                        >
                            <Tooltip permanent direction="top" className="max-w-40 text-center whitespace-normal">
                                <span className="block font-medium">{t(`counts.${row.status}` as const)}</span>
                                <span className="block text-xs">{row.external_id}</span>
                            </Tooltip>
                        </GeoJSON>
                    ))}
                </MapContainer>
            </div>
            <p className="px-4 py-3 text-sm text-muted-foreground">{t('missing_map_note')}</p>
        </section>
    );
}

function changeColor(status: string): string {
    return status === 'unchanged' ? '#64748b' : status === 'new' ? '#15803d' : status === 'missing' ? '#c2410c' : '#2563eb';
}

function ChangesMapBounds({ rows, fit }: { rows: Row[]; fit: number }) {
    const map = useMap();
    useEffect(() => {
        map.invalidateSize();
        const bounds = latLngBounds([]);
        for (const row of rows) {
            bounds.extend(geoJSON((row.after ?? row.before)!.geometry).getBounds());
        }
        if (bounds.isValid()) map.fitBounds(bounds, { padding: [60, 60], maxZoom: 20 });
    }, [map, rows, fit]);
    return null;
}
