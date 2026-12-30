import type { SourceRow, SourceStatusKey } from './source-status';

export type Sources = { data: SourceRow[]; attention: SourceStatusKey[] };
export type SourceFilters = {
    search: string;
    status: 'all' | 'attention' | SourceStatusKey;
    type: 'all' | SourceRow['target_type'];
    country: string | null;
    page: number;
    source?: number | null;
};

export function sourcePage({ data, attention }: Sources, filters: SourceFilters) {
    const needle = filters.search.trim().toLowerCase();
    const matches = data.filter((row) => {
        if (filters.type !== 'all' && filters.type !== row.target_type) return false;
        if (filters.country && filters.country !== row.country) return false;
        if (filters.status === 'attention' ? !attention.includes(row.status) : filters.status !== 'all' && filters.status !== row.status)
            return false;
        return !needle || [row.name, row.code, row.municipality_name, row.municipality_code, row.publisher].join(' ').toLowerCase().includes(needle);
    });
    const size = 25;
    const last = Math.max(1, Math.ceil(matches.length / size));
    const page = Math.min(filters.page, last);
    const start = (page - 1) * size;
    return {
        rows: matches.slice(start, start + size),
        pagination: { current_page: page, last_page: last, from: start + 1, to: Math.min(start + size, matches.length), total: matches.length },
    };
}
