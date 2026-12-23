import { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';

type InstallPromptEvent = Event & {
    prompt: () => Promise<void>;
    userChoice: Promise<{ outcome: 'accepted' | 'dismissed' }>;
};

export default function InstallAppCard() {
    const [installEvent, setInstallEvent] = useState<InstallPromptEvent | null>(null);
    const [installing, setInstalling] = useState(false);

    useEffect(() => {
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

    return (
        <Card className="mt-4 rounded-2xl border border-border/60 bg-card shadow-sm">
            <CardContent className="space-y-3 p-6">
                <div>
                    <h2 className="text-base font-semibold text-foreground">Install Simple Case Management app</h2>
                    <p className="mt-1 text-sm text-muted-foreground">
                        Add Simple Case Management to your home screen for quicker access to your matters, tasks and key dates on your phone.
                    </p>
                </div>
                <ul className="space-y-2 text-sm text-muted-foreground">
                    <li>
                        On Android, open the browser menu and choose <strong className="font-semibold text-foreground">Install app</strong> or <strong className="font-semibold text-foreground">Add to Home screen</strong>.
                    </li>
                    <li>
                        On iPhone, open Simple Case Management in Safari, tap <strong className="font-semibold text-foreground">Share</strong>, then <strong className="font-semibold text-foreground">Add to Home Screen</strong>.
                    </li>
                </ul>
                {installEvent && (
                    <Button type="button" variant="outline" size="sm" onClick={install} disabled={installing}>
                        {installing ? 'Installing…' : 'Install app'}
                    </Button>
                )}
            </CardContent>
        </Card>
    );
}
