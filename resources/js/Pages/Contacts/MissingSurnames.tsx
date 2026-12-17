import { Head, Link } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, CardContent } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { ArrowLeft } from 'lucide-react';
import type { Contact } from '@/types';

interface Props {
    contacts: Contact[];
}

/** dd.mm.yyyy in UK time. */
function formatUkDots(value: string | null | undefined): string {
    if (!value) return '—';
    const d = new Date(value);
    if (Number.isNaN(d.getTime())) return '—';
    const parts = new Intl.DateTimeFormat('en-GB', {
        timeZone: 'Europe/London',
        day: '2-digit',
        month: '2-digit',
        year: 'numeric',
    }).formatToParts(d);
    const day = parts.find((p) => p.type === 'day')?.value ?? '';
    const month = parts.find((p) => p.type === 'month')?.value ?? '';
    const year = parts.find((p) => p.type === 'year')?.value ?? '';
    return `${day}.${month}.${year}`;
}

export default function MissingSurnames({ contacts }: Props) {
    return (
        <AppLayout title="Missing surnames">
            <Head title="Missing surnames" />

            <div className="flex flex-col gap-3 mb-6">
                <Button asChild variant="ghost" size="sm" className="w-fit text-muted-foreground hover:text-foreground">
                    <Link href="/contacts">
                        <ArrowLeft className="h-4 w-4 mr-2" />
                        Back to Contacts
                    </Link>
                </Button>
                <div>
                    <h1 className="text-2xl font-extrabold tracking-tight">Individuals missing a surname</h1>
                    <p className="mt-1 text-sm text-muted-foreground max-w-2xl">
                        These people are already on file with no last name. Nothing has been changed.
                        Open a contact to add the surname.
                    </p>
                </div>
            </div>

            <Card className="rounded-2xl border border-border/60 bg-card shadow-sm overflow-hidden">
                <CardContent className="p-0">
                    {contacts.length === 0 ? (
                        <p className="px-6 py-16 text-center text-sm text-muted-foreground">
                            Every individual contact has a last name.
                        </p>
                    ) : (
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="border-b border-border/60 text-left text-xs font-medium text-muted-foreground">
                                    <th className="px-4 py-3 font-medium">Name</th>
                                    <th className="px-4 py-3 font-medium">Email</th>
                                    <th className="px-4 py-3 font-medium">Phone</th>
                                    <th className="px-4 py-3 font-medium">Added</th>
                                    <th className="px-4 py-3 font-medium"><span className="sr-only">Actions</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                {contacts.map((contact) => (
                                    <tr key={contact.id} className="border-b border-border/40 last:border-0">
                                        <td className="px-4 py-3 font-medium text-foreground">{contact.full_name || contact.name}</td>
                                        <td className="px-4 py-3 text-muted-foreground">{contact.email || '—'}</td>
                                        <td className="px-4 py-3 text-muted-foreground">{contact.phone || '—'}</td>
                                        <td className="px-4 py-3 tabular-nums text-muted-foreground">{formatUkDots(contact.created_at)}</td>
                                        <td className="px-4 py-3 text-right">
                                            <Button asChild variant="outline" size="sm">
                                                <Link href={`/contacts/${contact.id}/edit`}>Add surname</Link>
                                            </Button>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}
                </CardContent>
            </Card>
        </AppLayout>
    );
}
