import { Button } from '@/components/ui/button';
import { PaginatedResponse } from '@/types';
import { router } from '@inertiajs/react';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { useTranslation } from 'react-i18next';

type Props =
    | {
          pagination: Pick<PaginatedResponse, 'current_page' | 'last_page' | 'from' | 'to' | 'total'>;
          onPageChange: (page: number) => void;
          preserveScroll?: never;
      }
    | {
          onPageChange?: never;
          pagination: PaginatedResponse;
          preserveScroll?: boolean;
      };

export function DataTablePagination({ pagination, preserveScroll = true, onPageChange }: Props) {
    const { t } = useTranslation('global/common');
    const { current_page: current, last_page: last } = pagination;
    const goTo = (page: number, url?: string | null) => {
        if (onPageChange) onPageChange(page);
        else if (url) router.get(url, {}, { preserveScroll });
    };
    const links = onPageChange
        ? Array.from({ length: last }, (_, i) => i + 1)
              .filter((page) => page === 1 || page === last || Math.abs(page - current) <= 2)
              .flatMap((page, i, pages) => [
                  ...(page - pages[i - 1] > 1 ? [{ label: '...', active: false, url: null }] : []),
                  { label: String(page), active: page === current, url: null },
              ])
        : pagination.links;

    return (
        <div className="flex flex-wrap items-center justify-between gap-3 text-sm">
            <p className="text-muted-foreground">
                {pagination.total === 0
                    ? t('table.no_results')
                    : t('table.results', { from: pagination.from, to: pagination.to, total: pagination.total })}
            </p>
            {pagination.last_page > 1 && (
                <nav aria-label={t('table.pagination')} className="flex max-w-full flex-wrap items-center gap-2">
                    <Button
                        variant="outline"
                        size="icon"
                        disabled={onPageChange ? current <= 1 : !pagination.prev_page_url}
                        onClick={() => goTo(current - 1, onPageChange ? null : pagination.prev_page_url)}
                        aria-label={t('table.previous_page')}
                    >
                        <ChevronLeft className="size-4" />
                    </Button>
                    <div className="hidden flex-wrap items-center gap-1 sm:flex">
                        {links
                            ?.filter((link) => /^\d+$/.test(link.label) || link.label === '...')
                            .map((link, index) =>
                                link.label === '...' ? (
                                    <span key={index} className="px-1 text-muted-foreground">
                                        …
                                    </span>
                                ) : (
                                    <Button
                                        key={index}
                                        variant={link.active ? 'outline' : 'ghost'}
                                        size="icon"
                                        disabled={!onPageChange && !link.url}
                                        aria-current={link.active ? 'page' : undefined}
                                        onClick={() => goTo(Number(link.label), link.url)}
                                    >
                                        {link.label}
                                    </Button>
                                ),
                            )}
                    </div>
                    <span className="text-muted-foreground sm:hidden">
                        {t('table.page', { current: pagination.current_page, total: pagination.last_page })}
                    </span>
                    <Button
                        variant="outline"
                        size="icon"
                        disabled={onPageChange ? current >= last : !pagination.next_page_url}
                        onClick={() => goTo(current + 1, onPageChange ? null : pagination.next_page_url)}
                        aria-label={t('table.next_page')}
                    >
                        <ChevronRight className="size-4" />
                    </Button>
                </nav>
            )}
        </div>
    );
}
