import { Input } from '@/components/ui/input';
import { router } from '@inertiajs/react';
import { Search } from 'lucide-react';
import { useEffect, useRef } from 'react';
import { useTranslation } from 'react-i18next';

type Params = Record<string, string | number | null>;

export function useImportSearch(url: string, name: 'search' | 'q', initialValue: string, params: Params) {
    const { t } = useTranslation('backend/imports');
    const input = useRef<HTMLInputElement>(null);
    const timer = useRef<ReturnType<typeof setTimeout>>(undefined);
    useEffect(() => () => clearTimeout(timer.current), [url]);

    function visit(changes: Params = {}, replace = false) {
        clearTimeout(timer.current);
        if (!input.current) return;
        const value = input.current.value.trim();
        const query = { ...params, ...changes, [name]: value || null };
        router.get(url, query, { preserveState: true, preserveScroll: true, replace });
    }

    function field(label: string, className: string) {
        return (
            <form
                className={className}
                onSubmit={(event) => {
                    event.preventDefault();
                    visit({}, true);
                }}
            >
                <Input
                    ref={input}
                    className="w-full pl-9"
                    name={name}
                    defaultValue={initialValue}
                    maxLength={200}
                    placeholder={label}
                    aria-label={label}
                    onChange={() => {
                        clearTimeout(timer.current);
                        timer.current = setTimeout(() => visit({}, true), 300);
                    }}
                />
                <button
                    type="submit"
                    className="absolute inset-y-0 left-0 flex w-9 items-center justify-center rounded-md text-muted-foreground hover:text-foreground focus-visible:outline-2 focus-visible:outline-ring"
                    aria-label={t('search')}
                >
                    <Search className="size-4" aria-hidden="true" />
                </button>
            </form>
        );
    }

    return { field, visit };
}
