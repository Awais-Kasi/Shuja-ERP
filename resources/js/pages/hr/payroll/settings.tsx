import { Head, Link, useForm } from '@inertiajs/react';
import {
    ArrowLeft,
    Plus,
    RotateCcw,
    Save,
    SlidersHorizontal,
    Trash2,
} from 'lucide-react';
import { type FormEvent } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type Settings = {
    eobi_wage_base: number;
    eobi_employee_rate: number;
    eobi_employer_rate: number;
    pf_rate: number;
};
type Slab = { lower_bound: string; base_tax: string; rate: string };
type SlabIn = { lower_bound: number; base_tax: number; rate: number };

const gradient = (from: string, to: string) => ({
    backgroundImage: `linear-gradient(135deg, ${from} 0%, ${to} 100%)`,
});
const pct = (fraction: number) =>
    String(Math.round(fraction * 1_000_000) / 10_000); // 0.0833 -> "8.33"

export default function PayrollSettings({
    settings,
    slabs,
    defaults,
}: {
    settings: Settings;
    slabs: SlabIn[];
    defaults: Settings;
}) {
    const form = useForm({
        eobi_wage_base: String(settings.eobi_wage_base),
        eobi_employee_rate: pct(settings.eobi_employee_rate),
        eobi_employer_rate: pct(settings.eobi_employer_rate),
        pf_rate: pct(settings.pf_rate),
        slabs: slabs.map((s) => ({
            lower_bound: String(s.lower_bound),
            base_tax: String(s.base_tax),
            rate: pct(s.rate),
        })) as Slab[],
    });

    const slabsError = (form.errors as Record<string, string>).slabs;
    // Row errors ("slabs.2.rate" …), each "Slab 3: …" — one line per row.
    const slabRowErrors = Object.entries(form.errors as Record<string, string>)
        .filter(([k]) => /^slabs\.\d+\./.test(k))
        .map(([k, m]) => `Slab ${Number(k.split('.')[1]) + 1}: ${m}`)
        .filter((m, i, all) => all.indexOf(m) === i);

    const setSlab = (i: number, field: keyof Slab, value: string) =>
        form.setData(
            'slabs',
            form.data.slabs.map((s, idx) =>
                idx === i ? { ...s, [field]: value } : s,
            ),
        );
    const addSlab = () =>
        form.setData('slabs', [
            ...form.data.slabs,
            { lower_bound: '', base_tax: '', rate: '' },
        ]);
    const removeSlab = (i: number) =>
        form.setData(
            'slabs',
            form.data.slabs.filter((_, idx) => idx !== i),
        );

    const resetDefaults = () => {
        form.setData('eobi_wage_base', String(defaults.eobi_wage_base));
        form.setData('eobi_employee_rate', pct(defaults.eobi_employee_rate));
        form.setData('eobi_employer_rate', pct(defaults.eobi_employer_rate));
        form.setData('pf_rate', pct(defaults.pf_rate));
    };

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((data) => ({
            eobi_wage_base: parseFloat(data.eobi_wage_base) || 0,
            eobi_employee_rate:
                (parseFloat(data.eobi_employee_rate) || 0) / 100,
            eobi_employer_rate:
                (parseFloat(data.eobi_employer_rate) || 0) / 100,
            pf_rate: (parseFloat(data.pf_rate) || 0) / 100,
            slabs: data.slabs.map((s) => ({
                lower_bound: parseFloat(s.lower_bound) || 0,
                base_tax: parseFloat(s.base_tax) || 0,
                rate: (parseFloat(s.rate) || 0) / 100,
            })),
        }));
        form.put('/hr/payroll/settings', { preserveScroll: true });
    };

    const rateField = (
        key: 'eobi_employee_rate' | 'eobi_employer_rate' | 'pf_rate',
        label: string,
    ) => (
        <div className="grid gap-1.5">
            <Label htmlFor={key}>{label}</Label>
            <div className="relative">
                <Input
                    id={key}
                    inputMode="decimal"
                    value={form.data[key]}
                    onChange={(e) => form.setData(key, e.target.value)}
                    className="pr-8 text-right font-mono"
                />
                <span className="text-muted-foreground pointer-events-none absolute top-1/2 right-3 -translate-y-1/2 text-sm">
                    %
                </span>
            </div>
            {form.errors[key] && (
                <p className="text-destructive text-xs">{form.errors[key]}</p>
            )}
        </div>
    );

    return (
        <>
            <Head title="Tankhwa Settings" />
            <form
                onSubmit={submit}
                className="mx-auto flex w-full max-w-3xl flex-1 flex-col gap-6 p-4 md:p-6"
            >
                <Link
                    href="/hr/payroll"
                    className="text-muted-foreground hover:text-foreground inline-flex w-fit items-center gap-1 text-sm"
                >
                    <ArrowLeft className="size-4" /> Tankhwa par wapas
                </Link>

                <div
                    className="relative overflow-hidden rounded-2xl p-6 text-white shadow-lg"
                    style={gradient('#312e81', '#4f46e5')}
                >
                    <SlidersHorizontal className="pointer-events-none absolute -right-4 -bottom-6 size-40 opacity-15" />
                    <div className="relative flex flex-wrap items-center justify-between gap-4">
                        <div>
                            <div className="text-xs font-medium tracking-widest text-indigo-200 uppercase">
                                Tankhwa
                            </div>
                            <h1 className="mt-1 text-3xl font-bold tracking-tight">
                                Tankhwa ki Settings
                            </h1>
                            <p className="mt-1 text-sm text-indigo-100/80">
                                Sarkari rates aur income-tax slabs. Tabdeeli
                                nayi tankhwa par lagegi.
                            </p>
                        </div>
                        <Button
                            type="submit"
                            disabled={form.processing}
                            className="bg-white text-indigo-700 hover:bg-white/90"
                        >
                            <Save className="size-4" /> Save karein
                        </Button>
                    </div>
                </div>

                {form.recentlySuccessful && (
                    <div className="rounded-md border border-emerald-500/40 bg-emerald-500/10 px-4 py-2.5 text-sm text-emerald-700 dark:text-emerald-400">
                        Settings save ho gayi.
                    </div>
                )}

                {/* EOBI & PF */}
                <div className="bg-card rounded-2xl border p-5 shadow-sm">
                    <div className="mb-4 flex items-center justify-between">
                        <h2 className="text-sm font-semibold tracking-wide uppercase">
                            EOBI &amp; Provident Fund
                        </h2>
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            onClick={resetDefaults}
                            className="text-muted-foreground"
                        >
                            <RotateCcw className="size-3.5" /> Pakistan defaults
                        </Button>
                    </div>
                    <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <div className="grid gap-1.5">
                            <Label htmlFor="eobi_wage_base">
                                EOBI ki tankhwa-had (Rs)
                            </Label>
                            <Input
                                id="eobi_wage_base"
                                inputMode="decimal"
                                value={form.data.eobi_wage_base}
                                onChange={(e) =>
                                    form.setData(
                                        'eobi_wage_base',
                                        e.target.value,
                                    )
                                }
                                className="text-right font-mono"
                            />
                            {form.errors.eobi_wage_base && (
                                <p className="text-destructive text-xs">
                                    {form.errors.eobi_wage_base}
                                </p>
                            )}
                        </div>
                        {rateField('eobi_employee_rate', 'EOBI — mulazim ka')}
                        {rateField('eobi_employer_rate', 'EOBI — malik ka')}
                        {rateField('pf_rate', 'Provident Fund (basic ka)')}
                    </div>
                    <p className="text-muted-foreground mt-3 text-xs">
                        EOBI tay-shuda tankhwa-had par lagta hai; PF har mulazim
                        ki basic tankhwa ka hissa hai, jise malik bhi barabar
                        deta hai. Agar aap ke yahan PF nahi to PF 0% rakhein.
                    </p>
                </div>

                {/* Tax slabs */}
                <div className="bg-card rounded-2xl border p-5 shadow-sm">
                    <div className="mb-4 flex items-center justify-between">
                        <h2 className="text-sm font-semibold tracking-wide uppercase">
                            Saalana Income Tax ke Slab
                        </h2>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={addSlab}
                        >
                            <Plus className="size-4" /> Slab Shamil Karein
                        </Button>
                    </div>
                    {slabsError && (
                        <div className="border-destructive/40 bg-destructive/10 text-destructive mb-3 rounded-md border px-3 py-2 text-xs">
                            {slabsError}
                        </div>
                    )}
                    <div className="overflow-x-auto rounded-lg border">
                        <table className="w-full min-w-[520px] text-sm">
                            <thead className="bg-muted/50 text-muted-foreground">
                                <tr className="[&>th]:px-3 [&>th]:py-2 [&>th]:text-left [&>th]:font-medium">
                                    <th>Saalana aamdani (se upar)</th>
                                    <th>Itni aamdani par fixed tax</th>
                                    <th className="w-28">Us se upar rate</th>
                                    <th className="w-10"></th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {form.data.slabs.map((s, i) => (
                                    <tr
                                        key={i}
                                        className="[&>td]:px-3 [&>td]:py-1.5"
                                    >
                                        <td>
                                            <Input
                                                inputMode="decimal"
                                                value={s.lower_bound}
                                                onChange={(e) =>
                                                    setSlab(
                                                        i,
                                                        'lower_bound',
                                                        e.target.value,
                                                    )
                                                }
                                                className="text-right font-mono"
                                                placeholder="0"
                                            />
                                        </td>
                                        <td>
                                            <Input
                                                inputMode="decimal"
                                                value={s.base_tax}
                                                onChange={(e) =>
                                                    setSlab(
                                                        i,
                                                        'base_tax',
                                                        e.target.value,
                                                    )
                                                }
                                                className="text-right font-mono"
                                                placeholder="0"
                                            />
                                        </td>
                                        <td>
                                            <div className="relative">
                                                <Input
                                                    inputMode="decimal"
                                                    value={s.rate}
                                                    onChange={(e) =>
                                                        setSlab(
                                                            i,
                                                            'rate',
                                                            e.target.value,
                                                        )
                                                    }
                                                    className="pr-7 text-right font-mono"
                                                    placeholder="0"
                                                />
                                                <span className="text-muted-foreground pointer-events-none absolute top-1/2 right-2.5 -translate-y-1/2 text-xs">
                                                    %
                                                </span>
                                            </div>
                                        </td>
                                        <td className="text-center">
                                            {form.data.slabs.length > 1 && (
                                                <Button
                                                    type="button"
                                                    variant="ghost"
                                                    size="icon"
                                                    onClick={() =>
                                                        removeSlab(i)
                                                    }
                                                >
                                                    <Trash2 className="text-muted-foreground size-4" />
                                                </Button>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    {slabRowErrors.length > 0 && (
                        <div className="border-destructive/40 bg-destructive/10 text-destructive mt-3 rounded-md border px-3 py-2 text-xs">
                            {slabRowErrors.map((m) => (
                                <div key={m}>{m}</div>
                            ))}
                        </div>
                    )}
                    <p className="text-muted-foreground mt-3 text-xs">
                        Pehla slab 0 se shuru hona chahiye. Tax = &quot;fixed
                        tax&quot; + (saalana aamdani − &quot;se upar&quot;) ×
                        rate — jis sab se oonche slab tak aamdani pohanchti hai
                        us ke hisaab se. Har mahine ka tax = saalana tax ÷ 12.
                    </p>
                </div>
            </form>
        </>
    );
}
