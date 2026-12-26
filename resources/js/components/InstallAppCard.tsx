import { Link } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { useInstallPrompt } from '@/lib/installPrompt';

export default function InstallAppCard() {
    const { canInstall, installing, install } = useInstallPrompt();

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
                <div className="flex flex-wrap items-center gap-2">
                    {canInstall && (
                        <Button type="button" onClick={install} disabled={installing}>
                            {installing ? 'Installing…' : 'Install app'}
                        </Button>
                    )}
                    <Link href="/install-app" className="text-sm font-medium text-[#007A78] underline underline-offset-2 hover:text-[#006361]">
                        How to install & use the app
                    </Link>
                </div>
            </CardContent>
        </Card>
    );
}
