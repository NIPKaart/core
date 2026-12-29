import { update } from '@/actions/App/Http/Controllers/Admin/DatasetImportController';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { Form } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';

type Claim = { external_id: string; rate: string | null };
export type IdentityGroup = {
    key: string;
    street: string;
    citation: string;
    extent: number;
    continuity?: {
        previous_ids: string[];
        incoming_ids: string[];
        previous_source: { source_attributes: { properties: { PARKING_RATE?: string } } };
    } | null;
    incoming: Claim[];
    retained: (Claim & { id: string })[];
};

export default function IdentityGroups({ deliveryId, token, groups }: { deliveryId: number; token: string; groups: IdentityGroup[] }) {
    const { t } = useTranslation('backend/imports');
    const [key, setKey] = useState(groups[0].key);
    const group = groups.find((item) => item.key === key) ?? groups[0];
    const [links, setLinks] = useState<Record<string, string>>({});
    const [preserve, setPreserve] = useState(false);
    const pair = preserve && group.continuity;
    const complete = group.incoming.every((item) => links[item.external_id]) && new Set(Object.values(links)).size === group.incoming.length;

    return (
        <Dialog
            onOpenChange={() => {
                setLinks({});
                setPreserve(false);
            }}
        >
            <DialogTrigger asChild>
                <Button variant="outline" size="sm">
                    {t('identity.groups')} ({groups.length})
                </Button>
            </DialogTrigger>
            <DialogContent className="max-h-[90dvh] overflow-y-auto sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>{t('identity.groups')}</DialogTitle>
                    <DialogDescription>{t('identity.group_hint')}</DialogDescription>
                </DialogHeader>
                <Select
                    value={group.key}
                    onValueChange={(value) => {
                        setKey(value);
                        setPreserve(false);
                        setLinks({});
                    }}
                >
                    <SelectTrigger aria-label={t('identity.groups')} className="w-full">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        {groups.map((item, index) => (
                            <SelectItem key={item.key} value={item.key}>
                                {index + 1}. {item.street} · {item.citation} · {item.extent}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
                {group.continuity && (
                    <div className="space-y-2 rounded-md border p-3 text-sm">
                        <p>{t('identity.pair_hint')}</p>
                        <Button
                            type="button"
                            aria-pressed={preserve}
                            variant="outline"
                            onClick={() => {
                                setLinks({});
                                setPreserve(!preserve);
                            }}
                        >
                            {t(preserve ? 'identity.individual' : 'identity.preserve')}
                        </Button>
                    </div>
                )}
                <Form key={group.key + String(preserve)} {...update.form(deliveryId)} options={{ preserveScroll: true }} className="space-y-4">
                    {({ errors, processing }) => (
                        <>
                            <input type="hidden" name="decision" value={pair ? 'preserve_group' : 'resolve_group'} />
                            <input type="hidden" name="review_token" value={token} />
                            <input type="hidden" name="group_key" value={group.key} />
                            {pair ? (
                                <div className="space-y-2 text-sm break-words">
                                    <p>
                                        {t('identity.old_rules')} · {pair.previous_ids.join(', ')}
                                    </p>
                                    <p>
                                        {t('identity.new_rules')} · {pair.incoming_ids.join(', ')}
                                    </p>
                                    <p>
                                        {t('identity.rate_change')} · {pair.previous_source.source_attributes.properties.PARKING_RATE || t('unknown')}{' '}
                                        → {group.incoming[0].rate || t('unknown')}
                                    </p>
                                </div>
                            ) : (
                                <>
                                    {group.incoming.map(({ external_id, rate }) => (
                                        <div key={external_id} className="space-y-2">
                                            <Label htmlFor={external_id}>
                                                {t('identity.incoming_rule')} · {external_id} · {rate || t('unknown')}
                                            </Label>
                                            <Select
                                                value={links[external_id] ?? ''}
                                                disabled={processing}
                                                onValueChange={(value) => setLinks((current) => ({ ...current, [external_id]: value }))}
                                            >
                                                <SelectTrigger id={external_id} className="w-full">
                                                    <SelectValue placeholder={t('identity.choose_rule')} />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    {group.retained.map((item) => (
                                                        <SelectItem
                                                            key={item.id}
                                                            value={item.id}
                                                            disabled={item.id !== links[external_id] && Object.values(links).includes(item.id)}
                                                        >
                                                            {item.external_id} · {item.rate || t('unknown')}
                                                        </SelectItem>
                                                    ))}
                                                </SelectContent>
                                            </Select>
                                            <input type="hidden" name="group_targets[]" value={links[external_id] ?? ''} />
                                        </div>
                                    ))}
                                    <div className="flex flex-wrap gap-2">
                                        <Button type="button" variant="outline" onClick={() => setLinks({})} disabled={processing}>
                                            {t('identity.clear_links')}
                                        </Button>
                                    </div>
                                </>
                            )}
                            <Label htmlFor="group-reason">{t(pair ? 'identity.pair_reason' : 'identity.link_reason')}</Label>
                            <Textarea id="group-reason" name="reason" required maxLength={2000} />
                            {Array.from(new Set(Object.values(errors))).map((message) => (
                                <p key={message} role="alert" className="text-sm text-destructive">
                                    {message}
                                </p>
                            ))}
                            <Button disabled={(!pair && !complete) || processing} type="submit">
                                {t(pair ? 'identity.save_pair' : 'identity.save_links')} ({group.incoming.length})
                            </Button>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
