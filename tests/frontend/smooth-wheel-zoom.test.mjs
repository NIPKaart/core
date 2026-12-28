import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import ts from 'typescript';

const source = ts.transpileModule(readFileSync(new URL('../../resources/js/components/map/smooth-wheel-zoom.tsx', import.meta.url), 'utf8'), {
    compilerOptions: { module: ts.ModuleKind.CommonJS },
}).outputText;

function mount() {
    const listeners = {};
    let timeout;
    let onMoveEnd;
    let frame;
    let location = 'initial location';
    const destinations = [];
    const pointerAt = (x) => ({ equals: (other) => x === other.x, subtract: () => x, x });
    const map = {
        getContainer: () => ({ addEventListener: (type, handler) => (listeners[type] = handler) }),
        getSize: () => ({ divideBy: () => 0 }),
        getZoom: () => 10,
        getMinZoom: () => 0,
        getMaxZoom: () => 22,
        containerPointToLatLng: () => location,
        mouseEventToContainerPoint: (event) => pointerAt(event.x),
        project: (anchor) => ({ subtract: () => anchor }),
        unproject: (anchor) => anchor,
        _stop() {},
        _moveStart: () => destinations.push('start'),
        _move: (anchor, zoom, options) => destinations.push([anchor, zoom, options.pinch]),
        _moveEnd: () => {
            destinations.push('end');
            onMoveEnd();
        },
        flyTo: (anchor, zoom) => destinations.push([anchor, zoom]),
        on: (_, handler) => (onMoveEnd = handler),
    };
    const context = {
        exports: {},
        require: (name) =>
            ({
                leaflet: { DomEvent: { getWheelDelta: (event) => event.delta } },
                react: { useEffect: (effect) => effect() },
                'react-leaflet': { useMap: () => map },
            })[name],
        navigator: { maxTouchPoints: 0 },
        window: {
            clearTimeout: () => (timeout = undefined),
            setTimeout: (callback) => (timeout = callback),
            cancelAnimationFrame: () => (frame = undefined),
            matchMedia: () => ({ matches: false }),
            requestAnimationFrame: (callback) => {
                frame = callback;
                return 1;
            },
        },
    };
    vm.runInNewContext(source, context);
    context.exports.SmoothWheelZoom();

    return {
        destinations,
        dispatch: (type, data) => listeners[type]({ type, preventDefault() {}, ...data }),
        frame: () => frame(),
        idle: () => timeout(),
        settle: onMoveEnd,
        setLocation: (value) => (location = value),
    };
}

test('wheel updates retarget the running zoom without moving its anchor until the cursor moves', () => {
    const { destinations, dispatch, frame, settle, setLocation } = mount();
    const scroll = (delta, x) => {
        dispatch('wheel', { delta, x });
        frame();
    };
    scroll(120, 100);
    setLocation('intermediate location');
    scroll(-60, 100);
    scroll(120, 200);
    settle();
    setLocation('settled location');
    scroll(120, 200);

    assert.deepEqual(destinations, [
        ['initial location', 10.5],
        ['initial location', 10.25],
        ['intermediate location', 10.75],
        ['settled location', 10.5],
    ]);
});

test('pixel pinches combine per frame, reverse around the original anchor and settle once', () => {
    const { destinations, dispatch, frame, idle, setLocation } = mount();
    const pinch = (levels, x) => dispatch('wheel', { ctrlKey: true, deltaMode: 0, deltaY: -levels * 100 * Math.LN2, x });
    pinch(0.25, 100);
    pinch(0.75, 100);
    frame();
    setLocation('shifted location');
    pinch(-1, 101);
    frame();
    idle();
    assert.deepEqual(destinations, ['start', ['initial location', 11, true], ['initial location', 10, true], 'end']);
});

test('Safari uses cumulative scale, ignores duplicate wheel input and flushes the last frame at gesture end', () => {
    const { destinations, dispatch, frame } = mount();
    dispatch('gesturestart', { scale: 1, x: 100 });
    dispatch('gesturechange', { scale: 2 });
    dispatch('wheel', { ctrlKey: true, deltaMode: 0, deltaY: -30 });
    frame();
    dispatch('gesturechange', { scale: 0.5 });
    dispatch('gestureend', {});
    assert.deepEqual(destinations, ['start', ['initial location', 11, true], ['initial location', 9, true], 'end']);
});
