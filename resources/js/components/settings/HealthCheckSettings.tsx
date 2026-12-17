import { useState } from 'react';
import { router } from '@inertiajs/react';
import { Card, CardContent } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

interface StaffMember {
    id: string;
    full_name: string;
    email: string;
    is_firm_admin: boolean;
}

interface CheckRow {
    key: string;
    area: string;
    label: string;
    detail: string;
}

export interface HealthCheckSettingsData {
    weekly_recipient_ids: string[];
    monthly_recipient_ids: string[];
    serious_extra_recipient_ids: string[];
    thresholds: {
        dormant_days: number;
        deadline_warning_days: number;
        unbilled_time_days: number;
    };
    checks: {
        overdue_tasks: boolean;
        unbilled_time: boolean;
    };
    catalogue: {
        serious: CheckRow[];
        optional: CheckRow[];
        unavailable: CheckRow[];
    };
    staff: StaffMember[];
}

export default function HealthCheckSettings({ settings }: { settings: HealthCheckSettingsData }) {
    const [weekly, setWeekly] = useState(settings.weekly_recipient_ids);
    const [monthly, setMonthly] = useState(settings.monthly_recipient_ids);
    const [extra, setExtra] = useState(settings.serious_extra_recipient_ids);
    const [dormantDays, setDormantDays] = useState(String(settings.thresholds.dormant_days));
    const [warningDays, setWarningDays] = useState(String(settings.thresholds.deadline_warning_days));
    const [unbilledDays, setUnbilledDays] = useState(String(settings.thresholds.unbilled_time_days));
    const [overdueTasks, setOverdueTasks] = useState(settings.checks.overdue_tasks);
    const [unbilledTime, setUnbilledTime] = useState(settings.checks.unbilled_time);
    const [saving, setSaving] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});

    function toggle(list: string[], id: string, set: (next: string[]) => void) {
        set(list.includes(id) ? list.filter((item) => item !== id) : [...list, id]);
    }

    function save() {
        setSaving(true);
        router.put('/settings/health-check', {
            weekly_recipient_ids: weekly,
            monthly_recipient_ids: monthly,
            serious_extra_recipient_ids: extra,
            dormant_days: Number(dormantDays),
            deadline_warning_days: Number(warningDays),
            unbilled_time_days: Number(unbilledDays),
            checks: {
                overdue_tasks: overdueTasks,
                unbilled_time: unbilledTime,
            },
        }, {
            preserveScroll: true,
            onError: (next) => setErrors(next as Record<string, string>),
            onFinish: () => setSaving(false),
        });
    }

    return (
        <div className="space-y-4">
            <Card className="rounded-2xl border border-border/60 bg-card shadow-sm">
                <CardContent className="space-y-3 p-6">
                    <p className="text-sm font-semibold text-foreground">Serious checks — always on</p>
                    <p className="text-sm text-muted-foreground">These warn straight away and cannot be switched off. A serious problem is emailed within the hour.</p>
                    <ul className="space-y-2">
                        {settings.catalogue.serious.map((row) => (
                            <li key={row.key} className="text-sm">
                                <span className="font-medium text-foreground">{row.label}</span>
                                <span className="text-muted-foreground"> · {row.area}. {row.detail}</span>
                            </li>
                        ))}
                    </ul>
                </CardContent>
            </Card>

            <Card className="rounded-2xl border border-border/60 bg-card shadow-sm">
                <CardContent className="space-y-4 p-6">
                    <p className="text-sm font-semibold text-foreground">Checks you can turn off</p>
                    <label className="flex items-start gap-2 text-sm">
                        <input type="checkbox" className="mt-1 h-4 w-4 rounded accent-primary" checked={overdueTasks} onChange={(event) => setOverdueTasks(event.target.checked)} />
                        <span>
                            <span className="font-medium text-foreground">Overdue tasks</span>
                            <span className="block text-muted-foreground">Ordinary tasks past their due date. Key dates stay on even if this is off.</span>
                        </span>
                    </label>
                    <label className="flex items-start gap-2 text-sm">
                        <input type="checkbox" className="mt-1 h-4 w-4 rounded accent-primary" checked={unbilledTime} onChange={(event) => setUnbilledTime(event.target.checked)} />
                        <span>
                            <span className="font-medium text-foreground">Old unbilled time</span>
                            <span className="block text-muted-foreground">Billable time that has not been put on an invoice.</span>
                        </span>
                    </label>
                </CardContent>
            </Card>

            <Card className="rounded-2xl border border-border/60 bg-card shadow-sm">
                <CardContent className="space-y-3 p-6">
                    <p className="text-sm font-semibold text-foreground">Not available yet</p>
                    <ul className="space-y-2">
                        {settings.catalogue.unavailable.map((row) => (
                            <li key={row.key} className="text-sm text-muted-foreground">
                                <span className="font-medium text-foreground">{row.label}.</span> {row.detail}
                            </li>
                        ))}
                    </ul>
                </CardContent>
            </Card>

            <Card className="rounded-2xl border border-border/60 bg-card shadow-sm">
                <CardContent className="space-y-4 p-6">
                    <p className="text-sm font-semibold text-foreground">Limits</p>
                    <div className="grid gap-4 sm:grid-cols-3">
                        <div className="space-y-1.5">
                            <Label htmlFor="dormant_days">Quiet days for client money</Label>
                            <Input id="dormant_days" type="number" min={14} max={365} value={dormantDays} onChange={(event) => setDormantDays(event.target.value)} />
                            <p className="text-xs text-muted-foreground">Flag client money when a matter has been quiet for more than this many days. 14 to 365.</p>
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="deadline_warning_days">Days before a key date</Label>
                            <Input id="deadline_warning_days" type="number" min={1} max={90} value={warningDays} onChange={(event) => setWarningDays(event.target.value)} />
                            <p className="text-xs text-muted-foreground">Warn this many days before a limitation date, deadline or hearing.</p>
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="unbilled_time_days">Unbilled time, in days</Label>
                            <Input id="unbilled_time_days" type="number" min={7} max={365} value={unbilledDays} onChange={(event) => setUnbilledDays(event.target.value)} />
                            <p className="text-xs text-muted-foreground">Flag billable time older than this.</p>
                        </div>
                    </div>
                    <p className="text-sm text-muted-foreground">A client account reconciliation is always due after five weeks. That limit follows the SRA Accounts Rules and cannot be changed.</p>
                </CardContent>
            </Card>

            <RecipientCard
                title="Weekly email — Monday morning"
                hint="Choose the staff who receive the Monday summary. Emails go only to people at this firm."
                staff={settings.staff}
                selected={weekly}
                onToggle={(id) => toggle(weekly, id, setWeekly)}
                error={errors.weekly_recipient_ids}
            />
            <RecipientCard
                title="Monthly report — partners and the COFA"
                hint="These people see the whole firm and receive the monthly report and PDF. Firm admins can always open the report."
                staff={settings.staff}
                selected={monthly}
                onToggle={(id) => toggle(monthly, id, setMonthly)}
                error={errors.monthly_recipient_ids}
            />
            <RecipientCard
                title="Extra people for serious alerts"
                hint="Firm admins, the monthly recipients, and the fee earner on the file are told about a serious problem anyway. Tick anyone else who should be told straight away."
                staff={settings.staff.filter((member) => !member.is_firm_admin)}
                selected={extra}
                onToggle={(id) => toggle(extra, id, setExtra)}
                error={errors.serious_extra_recipient_ids}
            />

            <Button disabled={saving} onClick={save}>{saving ? 'Saving…' : 'Save health check'}</Button>
        </div>
    );
}

function RecipientCard({
    title, hint, staff, selected, onToggle, error,
}: {
    title: string;
    hint: string;
    staff: StaffMember[];
    selected: string[];
    onToggle: (id: string) => void;
    error?: string;
}) {
    return (
        <Card className="rounded-2xl border border-border/60 bg-card shadow-sm">
            <CardContent className="space-y-3 p-6">
                <p className="text-sm font-semibold text-foreground">{title}</p>
                <p className="text-sm text-muted-foreground">{hint}</p>
                <ul className="space-y-2">
                    {staff.map((member) => (
                        <li key={member.id}>
                            <label className="flex items-center gap-2 text-sm">
                                <input
                                    type="checkbox"
                                    className="h-4 w-4 rounded accent-primary"
                                    checked={selected.includes(member.id)}
                                    onChange={() => onToggle(member.id)}
                                />
                                <span className="text-foreground">{member.full_name}</span>
                                <span className="text-muted-foreground">{member.email}</span>
                            </label>
                        </li>
                    ))}
                </ul>
                {error && <p className="text-xs text-destructive">{error}</p>}
            </CardContent>
        </Card>
    );
}
