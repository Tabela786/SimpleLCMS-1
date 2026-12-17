import { router } from '@inertiajs/react';
import { useEffect, useRef } from 'react';

const dirtyIds = new Set<symbol>();
let bypassNext = false;
let installed = false;

const MESSAGE = 'You have unsaved work on this page. Leave without saving?';

function onBeforeUnload(event: BeforeUnloadEvent) {
    if (bypassNext || dirtyIds.size === 0) return;
    event.preventDefault();
    event.returnValue = '';
}

function ensureInstalled() {
    if (installed || typeof window === 'undefined') return;
    installed = true;
    window.addEventListener('beforeunload', onBeforeUnload);
    router.on('before', (event) => {
        if (event.detail.visit.prefetch) return;
        if (bypassNext) {
            bypassNext = false;
            return;
        }
        if (dirtyIds.size === 0) return;
        if (!window.confirm(MESSAGE)) {
            event.preventDefault();
        }
    });
}

/** Call immediately before a save that itself navigates, so the save is not treated as leaving. */
export function allowNextNavigation() {
    bypassNext = true;
}

/**
 * Warn before an Inertia navigation or a browser close/refresh while `dirty` is true.
 * Several forms can use this at once; the visitor is asked only once.
 */
export function useUnsavedChanges(dirty: boolean) {
    const id = useRef(Symbol('unsaved'));

    useEffect(() => {
        ensureInstalled();
        const key = id.current;
        if (dirty) dirtyIds.add(key);
        else dirtyIds.delete(key);
        return () => {
            dirtyIds.delete(key);
        };
    }, [dirty]);
}
