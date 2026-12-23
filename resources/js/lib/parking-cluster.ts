import type { FeatureGroup } from 'leaflet';
import { MarkerClusterGroup } from 'leaflet.markercluster';

export function createParkingCluster() {
    // The plugin supports Leaflet 1 at runtime, but its bundled types extend Leaflet 2’s generic FeatureGroup.
    return new MarkerClusterGroup({
        spiderfyOnMaxZoom: true,
        disableClusteringAtZoom: 16,
        maxClusterRadius: 100,
        removeOutsideVisibleBounds: true,
        chunkedLoading: true,
    }) as MarkerClusterGroup & FeatureGroup;
}
