import assert from 'node:assert/strict';
import test from 'node:test';

test('the parking layer can group and remove parking markers before attaching to a map', async () => {
    // Leaflet probes browser capabilities when imported.
    globalThis.window = { screen: {} };
    globalThis.document = { documentElement: { style: {} }, createElement: () => ({ getContext: () => null }) };

    const { createParkingCluster } = await import('../../resources/js/lib/parking-cluster.ts');
    const { default: L } = await import('leaflet');
    const group = createParkingCluster();
    assert.ok(group instanceof L.FeatureGroup);
    const marker = L.marker([52, 5]);

    group.addLayers([marker]);
    assert.equal(group.hasLayer(marker), true);
    group.removeLayers([marker]);
    assert.equal(group.hasLayer(marker), false);
});
