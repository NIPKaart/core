import type { RestrictionDay } from '@/types';
/** The one official page with parking rules for a place: its municipality's own, or the country's. */
export type ParkingRuleSource = { url: string; scope: 'municipality' | 'country'; name: string | null; host: string | null };

export type ParkingSpaceDetail = {
    id: string;
    latitude: number;
    longitude: number;
    orientation: EnumOption | null;
    country: string | null;
    province: string | null;
    municipality: string | null;
    street: string | null;
    amenity?: string | null;
    description?: string | null;
    rule?: ParkingRuleSource | null;
    parking_time?: number | null;
    under_sign?: EnumOption | null;
    under_sign_text?: string | null;
    restriction_days?: RestrictionDay[] | null;
    restriction_starts_at?: string | null;
    restriction_ends_at?: string | null;
    created_at: datetime;
    updated_at: datetime;
    is_favorited?: boolean;
    confirmed_today?: boolean;
    confirmations_count?: {
        confirmed: number;
    };
    last_confirmed_at?: datetime | null;
    reported_by_you?: boolean;
    improvement_pending?: boolean;
};

export type MunicipalParkingDetail = {
    provenance: {
        time_restriction?: string;
        name: string | null;
        attribution: string | null;
        url: string | null;
        terms_url: string | null;
        fetched_at: string | null;
        source_updated_at: string | null;
    };
    id: string;
    latitude: number;
    longitude: number;
    orientation: EnumOption | null;
    country: string | null;
    province: string | null;
    municipality: string | null;
    street: string | null;
    rule?: ParkingRuleSource | null;
    updated_at: datetime;
    is_favorited?: boolean;
    confirmed_today?: boolean;
    confirmations_count?: {
        confirmed: number;
    };
    last_confirmed_at?: datetime | null;
    reported_by_you?: boolean;
};

export type OffstreetParkingDetail = {
    id: string;
    latitude: number;
    longitude: number;
    name: string;
    type: 'garage' | 'parkandride' | 'parking_lot';
    country: string | null;
    province: string | null;
    municipality: string | null;
    availability: 'current' | 'closed' | 'stale' | 'unavailable' | 'unknown';
    /** Operator status of a current measurement: a live count, or open/full for sites without counts. */
    occupancy_status: 'counting' | 'open' | 'full' | null;
    observed_at: datetime | null;
    capacity: number | null;
    free_space: number | null;
    url: string | null;
    prices: json | null;
    updated_at: datetime;
    is_favorited?: boolean;
};

export type EnumOption = {
    value: string;
    label: string;
    description: string;
};
