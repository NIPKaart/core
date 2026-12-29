import { update } from '@/actions/App/Http/Controllers/Admin/DatasetImportController';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { Form } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';

export type IdentitySuggestion = {
    external_id: string;
    street: string | null;
    previous: string;
    previous_id: string;
    distance: number;
    contained: boolean;
    street_evidence?: 'same' | 'different' | 'missing' | null;
    edge?: number | null;
};

export default function IdentitySuggestions({
    deliveryId,
    token,
    suggestions,
}: {
    deliveryId: number;
    token: string;
    suggestions: IdentitySuggestion[];
}) {
    const { t, i18n } = useTranslation('backend/imports');
    const [selected, setSelected] = useState<string[]>([]);

    return (
        <Dialog onOpenChange={() => setSelected([])}>
            <DialogTrigger asChild>
                <Button variant="outline" size="sm">
                    {t('identity.compare_links')} ({suggestions.length})
                </Button>
            </DialogTrigger>
            <DialogContent className="max-h-[90dvh] overflow-y-auto sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>{t('identity.compare_links')}</DialogTitle>
                    <DialogDescription>{t('identity.link_hint')}</DialogDescription>
                </DialogHeader>
                <Form {...update.form(deliveryId)} options={{ preserveScroll: true }} className="space-y-4">
                    {({ errors, processing }) => (
                        <>
                            <input type="hidden" name="decision" value="confirm_suggestions" />
                            <input type="hidden" name="review_token" value={token} />
                            <div className="divide-y rounded-lg border">
                                {suggestions.map(({ external_id, street, previous, previous_id, distance, contained, edge, street_evidence }) => (
                                    <Label key={external_id} className="flex cursor-pointer items-start gap-3 p-3 leading-relaxed hover:bg-muted/50">
                                        <Checkbox
                                            className="mt-1"
                                            name="suggestion_ids[]"
                                            value={external_id}
                                            checked={selected.includes(external_id)}
                                            onCheckedChange={(checked) =>
                                                setSelected((ids) =>
                                                    checked === true ? [...ids, external_id] : ids.filter((id) => id !== external_id),
                                                )
                                            }
                                            disabled={processing}
                                        />
                                        <span className="min-w-0 break-words">
                                            <span className="block">
                                                {previous} (#{previous_id}) → {street || t('unknown')} (#{external_id})
                                            </span>
                                            <span className="text-xs text-muted-foreground">
                                                {edge != null
                                                    ? t('identity.near_edge', { cm: Math.max(1, Math.round(edge * 100)) })
                                                    : !contained
                                                      ? t('identity.similar')
                                                      : street_evidence === 'missing'
                                                        ? t('identity.street_missing')
                                                        : street_evidence === 'different'
                                                          ? t('identity.street_different')
                                                          : t('identity.contained')}{' '}
                                                · {t('identity.link_distance')} {distance.toLocaleString(i18n.language)} m
                                            </span>
                                        </span>
                                    </Label>
                                ))}
                            </div>
                            <Label htmlFor="link-reason">{t('identity.link_reason')}</Label>
                            <Textarea id="link-reason" name="reason" required maxLength={2000} />
                            {Object.values(errors).map((message) => (
                                <p role="alert" key={message} className="text-sm text-destructive">
                                    {message}
                                </p>
                            ))}
                            <Button disabled={!selected.length || processing} type="submit">
                                {t('identity.save_links')} ({selected.length})
                            </Button>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
