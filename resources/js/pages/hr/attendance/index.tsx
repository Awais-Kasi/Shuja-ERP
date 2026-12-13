import { Head, router, useForm } from '@inertiajs/react';
import { CalendarCheck, CalendarX, Plane } from 'lucide-react';
import { type FormEvent } from 'react';
import { useConfirm } from '@/components/confirm-dialog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { attendanceLabel } from '@/lib/labels';

type Row = {
    employee_id: number;
    code: string;
    name: string;
    department: string | null;
    status: string;
    remarks: string | null;
};
type Summary = { present: number; absent: number; leave: number };

const gradient = (from: string, to: string) => ({
    backgroundImage: `linear-gradient(135deg, ${from} 0%, ${to} 100%)`,
});

const statusStyle: Record<string, string> = {
    present: 'text-emerald-600 dark:text-emerald-400',
    absent: 'text-rose-600 dark:text-rose-400',
    leave: 'text-amber-600 dark:text-amber-400',
    half_day: 'text-sky-600 dark:text-sky-400',
    holiday: 'text-muted-foreground',
};

export default function AttendanceIndex({
    date,
    rows,
    statuses,
    savedCount = 0,
}: {
    date: string;
    rows: Row[];
    statuses: string[];
    summary?: Summary;
    savedCount?: number;
}) {
    const form = useForm<{ date: string; rows: Row[] }>({ date, rows });
    const confirm = useConfirm();
    // Tiles follow what is on screen right now, not only what was saved.
    const count = (status: string) =>
        form.data.rows.filter((r) => r.status === status).length;
    const errorList = Array.from(
        new Set(Object.values(form.errors as Record<string, string>)),
    );

    const setStatus = (i: number, status: string) =>
        form.setData(
            'rows',
            form.data.rows.map((r, idx) => (idx === i ? { ...r, status } : r)),
        );
    const setRemarks = (i: number, remarks: string) =>
        form.setData(
            'rows',
            form.data.rows.map((r, idx) => (idx === i ? { ...r, remarks } : r)),
        );
    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post('/hr/attendance', { preserveScroll: true });
    };
    const changeDate = async (d: string) => {
        if (
            form.isDirty &&
            !(await confirm({
                title: 'Tabdeeliyan save nahi huin',
                body: 'Is din ki hazri mein ki gayi tabdeeliyan abhi save nahi huin. Tareekh badalne se woh chali jayengi.',
                confirmLabel: 'Haan, tareekh badlein',
                destructive: true,
            }))
        ) {
            return;
        }
        router.get('/hr/attendance', { date: d }, { preserveState: false });
    };

    const tiles = [
        {
            label: 'Hazir',
            value: count('present'),
            icon: CalendarCheck,
            from: '#10b981',
            to: '#0f766e',
        },
        {
            label: 'Chutti',
            value: count('leave'),
            icon: Plane,
            from: '#f59e0b',
            to: '#c2410c',
        },
        {
            label: 'Ghair-hazir',
            value: count('absent'),
            icon: CalendarX,
            from: '#f43f5e',
            to: '#be185d',
        },
    ];

    return (
        <>
            <Head title="Hazri" />
            <form
                onSubmit={submit}
                className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6"
            >
                <div
                    className="relative overflow-hidden rounded-2xl p-6 text-white shadow-lg"
                    style={gradient('#065f46', '#0d9488')}
                >
                    <CalendarCheck className="pointer-events-none absolute -right-4 -bottom-6 size-40 opacity-15" />
                    <div className="relative flex flex-wrap items-end justify-between gap-4">
                        <div>
                            <div className="text-xs font-medium tracking-widest text-emerald-200 uppercase">
                                Mulazim
                            </div>
                            <h1 className="mt-1 text-3xl font-bold tracking-tight">
                                Rozana Hazri
                            </h1>
                            <p className="mt-1 text-sm text-emerald-100/80">
                                Har mulazim ki hazri lagayein aur din ka
                                register save karein.
                            </p>
                        </div>
                        <div className="flex items-end gap-3">
                            <div className="grid gap-1.5">
                                <label className="text-xs font-medium text-emerald-100/80">
                                    Tareekh
                                </label>
                                <Input
                                    type="date"
                                    value={form.data.date}
                                    onChange={(e) => changeDate(e.target.value)}
                                    className="bg-white/90 text-emerald-900"
                                />
                            </div>
                            <Button
                                type="submit"
                                disabled={
                                    form.processing ||
                                    form.data.rows.length === 0
                                }
                                className="bg-white text-emerald-700 hover:bg-white/90"
                            >
                                Hazri Save Karein
                            </Button>
                        </div>
                    </div>
                </div>

                {errorList.length > 0 && (
                    <div className="border-destructive/40 bg-destructive/10 text-destructive rounded-md border px-4 py-2.5 text-sm">
                        {errorList.map((m) => (
                            <div key={m}>{m}</div>
                        ))}
                    </div>
                )}

                {rows.length > 0 &&
                    (savedCount === 0 ? (
                        <div className="rounded-md border border-amber-500/40 bg-amber-500/10 px-4 py-2.5 text-sm text-amber-700 dark:text-amber-300">
                            Is din ki hazri abhi <b>save nahi hui</b> — sab
                            &quot;Hazir&quot; dikh rahe hain. Theek kar ke
                            &quot;Hazri Save Karein&quot; dabayein.
                        </div>
                    ) : savedCount < rows.length ? (
                        <div className="rounded-md border border-amber-500/40 bg-amber-500/10 px-4 py-2.5 text-sm text-amber-700 dark:text-amber-300">
                            {rows.length - savedCount} mulazim ki hazri abhi
                            save nahi hui — &quot;Hazri Save Karein&quot;
                            dabayein.
                        </div>
                    ) : (
                        <div className="rounded-md border border-emerald-500/40 bg-emerald-500/10 px-4 py-2.5 text-sm text-emerald-700 dark:text-emerald-300">
                            Is din ki hazri save hai.
                            {form.isDirty &&
                                ' (Nayi tabdeeliyan abhi save nahi huin.)'}
                        </div>
                    ))}

                <div className="grid gap-4 sm:grid-cols-3">
                    {tiles.map((t) => (
                        <div
                            key={t.label}
                            className="relative overflow-hidden rounded-2xl p-4 text-white shadow-md"
                            style={gradient(t.from, t.to)}
                        >
                            <t.icon className="absolute -right-3 -bottom-3 size-20 opacity-20" />
                            <div className="relative">
                                <div className="text-xs font-medium tracking-wide text-white/80 uppercase">
                                    {t.label}
                                </div>
                                <div className="mt-2 font-mono text-2xl font-bold tabular-nums">
                                    {t.value}
                                </div>
                            </div>
                        </div>
                    ))}
                </div>

                <div className="overflow-x-auto rounded-xl border">
                    <table className="w-full min-w-[640px] text-sm">
                        <thead className="bg-muted/50 text-muted-foreground">
                            <tr className="[&>th]:px-4 [&>th]:py-2.5 [&>th]:text-left [&>th]:font-medium">
                                <th className="w-28">Code</th>
                                <th>Naam</th>
                                <th>Shuba</th>
                                <th className="w-40">Halat</th>
                                <th>Tafseel</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {form.data.rows.length === 0 && (
                                <tr>
                                    <td
                                        colSpan={5}
                                        className="text-muted-foreground px-4 py-10 text-center"
                                    >
                                        Koi chaalu mulazim nahi.
                                    </td>
                                </tr>
                            )}
                            {form.data.rows.map((r, i) => (
                                <tr
                                    key={r.employee_id}
                                    className="hover:bg-muted/40 [&>td]:px-4 [&>td]:py-1.5"
                                >
                                    <td className="font-mono text-xs">
                                        {r.code}
                                    </td>
                                    <td className="font-medium">{r.name}</td>
                                    <td>{r.department ?? '—'}</td>
                                    <td>
                                        <Select
                                            value={r.status}
                                            onValueChange={(v) =>
                                                setStatus(i, v)
                                            }
                                        >
                                            <SelectTrigger
                                                className={`w-full ${statusStyle[r.status] ?? ''}`}
                                            >
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {statuses.map((s) => (
                                                    <SelectItem
                                                        key={s}
                                                        value={s}
                                                    >
                                                        {attendanceLabel(s)}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                    </td>
                                    <td>
                                        <Input
                                            value={r.remarks ?? ''}
                                            onChange={(e) =>
                                                setRemarks(i, e.target.value)
                                            }
                                            placeholder="—"
                                        />
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </form>
        </>
    );
}
