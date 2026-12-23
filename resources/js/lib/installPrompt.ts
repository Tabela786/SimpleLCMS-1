import { useEffect, useState } from 'react';

export type InstallPromptEvent = Event & {
    prompt: () => Promise<void>;
    userChoice: Promise<{ outcome: 'accepted' | 'dismissed' }>;
};

export function isStandaloneApp(): boolean {
    if (typeof window === 'undefined') return false;
    return window.matchMedia('(display-mode: standalone)').matches
        || Boolean((navigator as Navigator & { standalone?: boolean }).standalone);
}

export function useInstallPrompt() {
    const [installEvent, setInstallEvent] = useState<InstallPromptEvent | null>(null);
    const [installing, setInstalling] = useState(false);
    const [standalone, setStandalone] = useState(false);

    useEffect(() => {
        setStandalone(isStandaloneApp());
        const onPrompt = (event: Event) => {
            event.preventDefault();
            setInstallEvent(event as InstallPromptEvent);
        };
        window.addEventListener('beforeinstallprompt', onPrompt);
        return () => window.removeEventListener('beforeinstallprompt', onPrompt);
    }, []);

    const install = async () => {
        if (!installEvent) return;
        setInstalling(true);
        try {
            await installEvent.prompt();
            await installEvent.userChoice;
            setInstallEvent(null);
        } finally {
            setInstalling(false);
        }
    };

    return { canInstall: installEvent !== null, installing, standalone, install };
}
