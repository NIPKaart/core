import { DomEvent, type LatLng, type Map, type Point } from 'leaflet';
import { useEffect } from 'react';
import { useMap } from 'react-leaflet';

const WHEEL_PIXELS_PER_LEVEL = 240;
const ZOOM_DURATION_SECONDS = 0.16;

const PINCH_IDLE_MS = 120;

// Leaflet 1.9's TouchZoom lifecycle keeps tile and viewport work out of intermediate frames.
type PinchMap = Map & {
    _stop(): void;
    _moveStart(zoomChanged: boolean): void;
    _move(center: LatLng, zoom: number, options: { pinch: true }): void;
    _moveEnd(zoomChanged: boolean): void;
};

/** Retarget the zoom during a wheel gesture, with at most one update per frame. */
export function SmoothWheelZoom() {
    const map = useMap() as PinchMap;

    useEffect(() => {
        const container = map.getContainer();
        const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
        let frame: number | null = null;
        let targetZoom: number | null = null;
        let anchor: { pointer: Point; location: LatLng } | null = null;

        let pinching = false;
        let idle: number | undefined;
        let safariScale: number | null = null;

        const resetTarget = () => {
            window.clearTimeout(idle);
            pinching = false;
            safariScale = null;
            targetZoom = null;
            anchor = null;
            if (frame !== null) window.cancelAnimationFrame(frame);
            frame = null;
        };

        const move = () => {
            frame = null;
            if (targetZoom === null || !anchor) return;

            const offset = anchor.pointer.subtract(map.getSize().divideBy(2));
            const center = map.unproject(map.project(anchor.location, targetZoom).subtract(offset), targetZoom);
            if (pinching) {
                map._move(center, targetZoom, { pinch: true });
            } else if (reducedMotion.matches) {
                map.setView(center, targetZoom, { animate: false });
            } else {
                map.flyTo(center, targetZoom, { duration: ZOOM_DURATION_SECONDS });
            }
        };

        const finishPinch = () => {
            if (!pinching) return;
            if (frame !== null) {
                window.cancelAnimationFrame(frame);
                move();
            }
            map._moveEnd(true);
        };

        const beginPinch = (event: MouseEvent) => {
            resetTarget();
            map._stop();
            const pointer = map.mouseEventToContainerPoint(event);
            anchor = { pointer, location: map.containerPointToLatLng(pointer) };
            pinching = true;
            map._moveStart(true);
        };

        const zoomBy = (delta: number) => {
            const zoom = targetZoom ?? map.getZoom();
            const nextZoom = Math.max(map.getMinZoom(), Math.min(map.getMaxZoom(), zoom + delta));
            if (nextZoom === zoom) return;
            targetZoom = nextZoom;
            if (frame === null) frame = window.requestAnimationFrame(move);
        };

        const onWheel = (event: WheelEvent) => {
            // Chromium and Firefox encode trackpad scaling as Ctrl + pixel wheel.
            if (event.ctrlKey && event.deltaMode === 0) {
                event.preventDefault();
                if (safariScale !== null || !event.deltaY) return;
                if (!pinching) beginPinch(event);
                zoomBy(-event.deltaY / (100 * Math.LN2));
                window.clearTimeout(idle);
                idle = window.setTimeout(finishPinch, PINCH_IDLE_MS);
                return;
            }

            const delta = DomEvent.getWheelDelta(event);
            if (!delta) return;
            event.preventDefault();
            finishPinch();
            const pointer = map.mouseEventToContainerPoint(event);
            if (!anchor?.pointer.equals(pointer)) {
                anchor = { pointer, location: map.containerPointToLatLng(pointer) };
            }
            zoomBy(delta / WHEEL_PIXELS_PER_LEVEL);
        };

        // Safari reports cumulative scale relative to gesturestart.
        const onGesture = (event: Event) => {
            const gesture = event as MouseEvent & { scale: number };
            event.preventDefault();
            if (event.type === 'gesturestart') {
                if (!pinching) beginPinch(gesture);
                window.clearTimeout(idle);
                safariScale = gesture.scale || 1;
            } else if (event.type === 'gestureend') {
                finishPinch();
            } else if (safariScale !== null && gesture.scale > 0) {
                zoomBy(Math.log2(gesture.scale / safariScale));
                safariScale = gesture.scale;
            }
        };

        const gestures = navigator.maxTouchPoints > 0 ? [] : ['gesturestart', 'gesturechange', 'gestureend'];
        for (const type of gestures) container.addEventListener(type, onGesture, { passive: false });
        container.addEventListener('wheel', onWheel, { passive: false });
        map.on('moveend dragstart', resetTarget);

        return () => {
            for (const type of gestures) container.removeEventListener(type, onGesture);
            container.removeEventListener('wheel', onWheel);
            map.off('moveend dragstart', resetTarget);
            resetTarget();
        };
    }, [map]);

    return null;
}
