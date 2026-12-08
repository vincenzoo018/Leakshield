import { Head, router } from '@inertiajs/react';
import { FlaskConical, Loader2, Pencil, Plus, Trash2 } from 'lucide-react';
import { useMemo, useState } from 'react';
import LeakShieldLayout, { useLeakShieldCan } from '@/components/leakshield/LeakShieldLayout';
import { Field, Toggle, fieldStyles } from '@/components/leakshield/ui';
import { BaseModal } from '@/components/trackngo/BaseModal';
import { Panel, buttonStyles, tableStyles } from '@/components/trackngo/cart/CartUi';
import { ConfirmActionModal } from '@/components/trackngo/ConfirmActionModal';
import type { DetectorRow } from '@/lib/leakshield';
import { METHOD_LABEL } from '@/lib/leakshield';
import { cn } from '@/lib/utils';

type Props = {
    detectors: DetectorRow[];
    categories: Record<string, string>;
    methods: Record<string, string>;
    maskStyles: Record<string, string>;
    inUse: string[];
};

/** The payload of a custom rule, for a full save (toggling one sends its other fields too) */
const customPayload = (d: DetectorRow, changes: Partial<Record<string, unknown>> = {}) => ({
    entity_type: d.entity_type,
    label: d.label,
    description: d.description ?? '',
    category: d.category,
    pattern: d.pattern ?? '',
    base_score: d.base_score ?? 0.6,
    min_score: d.min_score,
    mask_style: d.mask_style ?? 'full',
    context_words: d.context_words,
    is_enabled: d.is_enabled,
    ...changes,
});

export default function LeakShieldDetectors({ detectors, categories, methods, maskStyles, inUse }: Props) {
    const can = useLeakShieldCan();
    const manage = can['rules.manage'];
    const [editing, setEditing] = useState<DetectorRow | null>(null);
    const [creating, setCreating] = useState(false);
    const [deleting, setDeleting] = useState<DetectorRow | null>(null);

    const groups = Object.keys(categories)
        .map((key) => ({ key, label: categories[key], items: detectors.filter((d) => d.category === key) }))
        .filter((g) => g.items.length > 0);
    const customCount = detectors.filter((d) => d.is_custom).length;

    const toggle = (d: DetectorRow) =>
        router.put(
            `/leakshield/rules/${d.id}`,
            d.is_custom ? customPayload(d, { is_enabled: !d.is_enabled }) : { is_enabled: !d.is_enabled, min_score: d.min_score, context_words: d.context_words },
            { preserveScroll: true },
        );

    return (
        <LeakShieldLayout
            title="Detection Rules"
            description={
                <>
                    What Presidio looks for. Pattern rules use regular expressions (card numbers also pass the Luhn check); names, places and dates come from spaCy named-entity
                    recognition. A context word just before a value raises its confidence, so a bare number is not reported but “TIN: 123-456-789” is.
                    {manage ? ' New sensitive-data formats can be added as custom rules, without changing the engine.' : ' Defined by the Data Protection Officer.'}
                </>
            }
            actions={
                manage && (
                    <button type="button" onClick={() => setCreating(true)} className={buttonStyles.primary}>
                        <Plus className="h-4 w-4" />
                        New custom rule
                    </button>
                )
            }
        >
            <Head title="Detection Rules" />

            <div className="grid gap-3 sm:grid-cols-3">
                {Object.entries(methods).map(([key, label]) => (
                    <div key={key} className="rounded-xl border border-slate-200 bg-white px-4 py-3 text-xs text-slate-600 shadow-xs">
                        <p className="text-[13px] font-semibold text-slate-900">{label}</p>
                        <p className="mt-0.5">
                            {key === 'ner' && 'spaCy model through Presidio’s SpacyRecognizer: person names, locations, dates.'}
                            {key === 'pattern' && `Regular expressions with context words: Philippine IDs, mobile and landline numbers, bank accounts, emails, secrets${customCount ? `, and ${customCount} custom rule${customCount === 1 ? '' : 's'}` : ''}.`}
                            {key === 'checksum' && 'A card-number pattern that must also pass the Luhn checksum before it is flagged.'}
                        </p>
                    </div>
                ))}
            </div>

            {groups.map((group) => (
                <Panel key={group.key} title={group.label}>
                    <div className="overflow-x-auto">
                        <table className={tableStyles.table}>
                            <thead className={tableStyles.head}>
                                <tr>
                                    <th className={tableStyles.th}>Data type</th>
                                    <th className={tableStyles.th}>Detection</th>
                                    <th className={`${tableStyles.th} text-right`}>Min. confidence</th>
                                    <th className={tableStyles.th}>Context words</th>
                                    <th className={tableStyles.th}>On</th>
                                    {manage && <th className={tableStyles.th} />}
                                </tr>
                            </thead>
                            <tbody>
                                {group.items.map((d) => (
                                    <tr key={d.id} className={cn(tableStyles.row, !d.is_enabled && 'opacity-60')}>
                                        <td className={`${tableStyles.td} max-w-[360px]`}>
                                            <p className="flex flex-wrap items-center gap-1.5 font-medium text-slate-900">
                                                {d.label}
                                                {d.is_custom && <span className="rounded-full bg-violet-50 px-1.5 py-0.5 text-[10px] font-semibold text-violet-700 ring-1 ring-violet-600/20 ring-inset">Custom</span>}
                                            </p>
                                            <p className="font-mono text-[11px] text-slate-500">{d.entity_type}</p>
                                            {d.is_custom && d.pattern && <p className="mt-0.5 truncate font-mono text-[11px] text-violet-800" title={d.pattern}>/{d.pattern}/</p>}
                                            {d.description && <p className="mt-0.5 text-xs text-slate-500">{d.description}</p>}
                                        </td>
                                        <td className={`${tableStyles.td} whitespace-nowrap`}>{METHOD_LABEL[d.method]}</td>
                                        <td className={`${tableStyles.td} text-right tabular-nums`}>{Math.round(d.min_score * 100)}%</td>
                                        <td className={`${tableStyles.td} max-w-[260px]`}>
                                            {d.supports_context ? (
                                                <div className="flex flex-wrap gap-1">
                                                    {d.context_words.length ? (
                                                        d.context_words.map((w) => (
                                                            <span key={w} className="rounded bg-teal-50 px-1.5 py-0.5 font-mono text-[11px] text-teal-800">
                                                                {w}
                                                            </span>
                                                        ))
                                                    ) : (
                                                        <span className="text-xs text-slate-400">none</span>
                                                    )}
                                                </div>
                                            ) : (
                                                <span className="text-xs text-slate-400">{d.method === 'ner' ? 'NER model' : 'not used'}</span>
                                            )}
                                        </td>
                                        <td className={tableStyles.td}>
                                            <Toggle checked={d.is_enabled} onChange={() => toggle(d)} label={`Detect ${d.label}`} disabled={!manage} />
                                        </td>
                                        {manage && (
                                            <td className={`${tableStyles.td} text-right whitespace-nowrap`}>
                                                <button type="button" onClick={() => setEditing(d)} className={buttonStyles.ghost}>
                                                    <Pencil className="h-3.5 w-3.5" /> Edit
                                                </button>
                                                {d.is_custom && (
                                                    <button
                                                        type="button"
                                                        onClick={() => setDeleting(d)}
                                                        disabled={inUse.includes(d.entity_type)}
                                                        title={inUse.includes(d.entity_type) ? 'Used by a policy: remove it from the policy first' : 'Delete this custom rule'}
                                                        className={`${buttonStyles.ghost} text-rose-600`}
                                                    >
                                                        <Trash2 className="h-3.5 w-3.5" />
                                                    </button>
                                                )}
                                            </td>
                                        )}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </Panel>
            ))}

            {editing && !editing.is_custom && <DetectorModal detector={editing} onClose={() => setEditing(null)} />}
            {(creating || editing?.is_custom) && (
                <CustomRuleModal
                    rule={editing?.is_custom ? editing : null}
                    categories={categories}
                    maskStyles={maskStyles}
                    onClose={() => {
                        setCreating(false);
                        setEditing(null);
                    }}
                />
            )}
            <ConfirmActionModal
                isOpen={!!deleting}
                onClose={() => setDeleting(null)}
                onConfirm={() => deleting && router.delete(`/leakshield/rules/${deleting.id}`, { preserveScroll: true, onFinish: () => setDeleting(null) })}
                title="Delete custom rule"
                message={`Delete "${deleting?.label}" (${deleting?.entity_type})? Past findings keep their counts; future scans stop looking for it.`}
                confirmText="Delete"
                isDestructive
            />
        </LeakShieldLayout>
    );
}

function DetectorModal({ detector, onClose }: { detector: DetectorRow; onClose: () => void }) {
    const [enabled, setEnabled] = useState(detector.is_enabled);
    const [score, setScore] = useState(detector.min_score);
    const [words, setWords] = useState(detector.context_words.join(', '));
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);

    const save = () => {
        setSaving(true);
        router.put(`/leakshield/rules/${detector.id}`, { is_enabled: enabled, min_score: score, context_words: splitWords(words) }, {
            preserveScroll: true,
            onError: (e) => setErrors(e),
            onSuccess: onClose,
            onFinish: () => setSaving(false),
        });
    };

    return (
        <BaseModal
            isOpen
            onClose={onClose}
            title={detector.label}
            identifier={detector.entity_type}
            description={detector.description ?? undefined}
            footer={
                <>
                    <button type="button" onClick={onClose} className={buttonStyles.secondary}>
                        Cancel
                    </button>
                    <button type="button" onClick={save} disabled={saving} className={buttonStyles.primary}>
                        {saving && <Loader2 className="h-4 w-4 animate-spin" />}
                        Save rule
                    </button>
                </>
            }
        >
            <label className="flex items-center justify-between gap-3 text-[13px] font-medium text-slate-800">
                Detect this data type
                <Toggle checked={enabled} onChange={setEnabled} label="Detect this data type" />
            </label>
            <Field label={`Minimum confidence: ${Math.round(score * 100)}%`} error={errors.min_score} hint="Findings below this confidence are ignored. Higher means fewer false alarms but more misses.">
                <input type="range" min={0.1} max={1} step={0.05} value={score} onChange={(e) => setScore(Number(e.target.value))} className="w-full accent-[#0066cc]" />
            </Field>
            {detector.supports_context && (
                <Field
                    label="Context words"
                    error={errors.context_words ?? Object.entries(errors).find(([k]) => k.startsWith('context_words.'))?.[1]}
                    hint="Single lower-case words, separated by commas. Presidio raises the confidence when one appears within five words before a value."
                >
                    <textarea rows={3} value={words} onChange={(e) => setWords(e.target.value)} className={fieldStyles.textarea} />
                </Field>
            )}
        </BaseModal>
    );
}

const splitWords = (words: string) =>
    words
        .split(/[,\n]/)
        .map((w) => w.trim().toLowerCase())
        .filter(Boolean);

/** Create or edit a custom pattern rule, with a test box to try the pattern on a made-up sample */
function CustomRuleModal({ rule, categories, maskStyles, onClose }: { rule: DetectorRow | null; categories: Record<string, string>; maskStyles: Record<string, string>; onClose: () => void }) {
    const [form, setForm] = useState({
        entity_type: rule?.entity_type ?? '',
        label: rule?.label ?? '',
        description: rule?.description ?? '',
        category: rule?.category ?? 'identifier',
        pattern: rule?.pattern ?? '',
        base_score: rule?.base_score ?? 0.6,
        min_score: rule?.min_score ?? 0.5,
        mask_style: rule?.mask_style ?? 'full',
        words: (rule?.context_words ?? []).join(', '),
        is_enabled: rule?.is_enabled ?? true,
    });
    const [sample, setSample] = useState('Employee no: EMP-1042');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);
    const set = <K extends keyof typeof form>(key: K, value: (typeof form)[K]) => setForm((f) => ({ ...f, [key]: value }));

    // Preview with the browser's regular expressions (the engine uses Python's; simple patterns behave the same)
    const preview = useMemo(() => {
        if (!form.pattern) {
            return { ok: true, matches: [] as string[] };
        }

        try {
            const re = new RegExp(form.pattern, 'gi');

            return { ok: true, matches: Array.from(sample.matchAll(re), (m) => m[0]).filter(Boolean).slice(0, 10) };
        } catch {
            return { ok: false, matches: [] as string[] };
        }
    }, [form.pattern, sample]);

    const save = () => {
        setSaving(true);
        const { words, ...rest } = form;
        const payload = { ...rest, context_words: splitWords(words) };
        const options = { preserveScroll: true, onError: (e: Record<string, string>) => setErrors(e), onSuccess: onClose, onFinish: () => setSaving(false) };

        if (rule) {
            router.put(`/leakshield/rules/${rule.id}`, payload, options);
        } else {
            router.post('/leakshield/rules', payload, options);
        }
    };

    return (
        <BaseModal
            isOpen
            onClose={onClose}
            title={rule ? `Edit custom rule` : 'New custom detection rule'}
            identifier={rule?.entity_type}
            description="A new sensitive-data format, built into the engine at the next scan. Add its code to a policy to raise alerts on it."
            icon={<FlaskConical className="h-5 w-5" />}
            maxWidth="max-w-2xl"
            footer={
                <>
                    <button type="button" onClick={onClose} className={buttonStyles.secondary}>
                        Cancel
                    </button>
                    <button type="button" onClick={save} disabled={saving} className={buttonStyles.primary}>
                        {saving && <Loader2 className="h-4 w-4 animate-spin" />}
                        Save rule
                    </button>
                </>
            }
        >
            <div className="grid gap-4 sm:grid-cols-2">
                <Field label="Name" required error={errors.label}>
                    <input value={form.label} onChange={(e) => set('label', e.target.value)} maxLength={80} className={fieldStyles.input} placeholder="Employee number" />
                </Field>
                <Field label="Code" required error={errors.entity_type} hint="Capital letters, digits and _. Policies refer to it.">
                    <input
                        value={form.entity_type}
                        onChange={(e) => set('entity_type', e.target.value.toUpperCase().replace(/[^A-Z0-9_]/g, '_'))}
                        disabled={!!rule}
                        maxLength={40}
                        className={`${fieldStyles.input} font-mono`}
                        placeholder="EMPLOYEE_NUMBER"
                    />
                </Field>
                <Field label="Pattern (regular expression)" required error={errors.pattern} className="sm:col-span-2" hint={preview.ok ? 'Case-insensitive. Example: \\bEMP-\\d{4}\\b' : 'This pattern does not compile.'}>
                    <input value={form.pattern} onChange={(e) => set('pattern', e.target.value)} maxLength={300} className={`${fieldStyles.input} font-mono`} placeholder="\bEMP-\d{4}\b" />
                </Field>
                <div className="rounded-lg border border-slate-200 bg-slate-50 p-3 sm:col-span-2">
                    <p className="mb-1.5 text-xs font-semibold text-slate-700">Try it on made-up text (never paste real data)</p>
                    <input value={sample} onChange={(e) => setSample(e.target.value)} className={fieldStyles.input} />
                    <p className="mt-1.5 text-xs text-slate-600">
                        {!form.pattern ? 'Enter a pattern to test it.' : !preview.ok ? 'Invalid pattern.' : preview.matches.length ? (
                            <>
                                Matches:{' '}
                                {preview.matches.map((m, i) => (
                                    <code key={i} className="mr-1 rounded bg-violet-100 px-1 text-violet-800">
                                        {m}
                                    </code>
                                ))}
                            </>
                        ) : (
                            'No match in this text.'
                        )}
                    </p>
                </div>
                <Field label="Category" required error={errors.category}>
                    <select value={form.category} onChange={(e) => set('category', e.target.value)} className={fieldStyles.input}>
                        {Object.entries(categories).map(([value, label]) => (
                            <option key={value} value={value}>
                                {label}
                            </option>
                        ))}
                    </select>
                </Field>
                <Field label="Masking" required error={errors.mask_style}>
                    <select value={form.mask_style} onChange={(e) => set('mask_style', e.target.value as 'last4' | 'full')} className={fieldStyles.input}>
                        {Object.entries(maskStyles).map(([value, label]) => (
                            <option key={value} value={value}>
                                {label}
                            </option>
                        ))}
                    </select>
                </Field>
                <Field label={`Pattern confidence: ${Math.round(form.base_score * 100)}%`} error={errors.base_score} hint="The score a match gets. Below the minimum, only a context word can raise it enough.">
                    <input type="range" min={0.1} max={1} step={0.05} value={form.base_score} onChange={(e) => set('base_score', Number(e.target.value))} className="w-full accent-[#0066cc]" />
                </Field>
                <Field label={`Minimum confidence: ${Math.round(form.min_score * 100)}%`} error={errors.min_score} hint="Findings below this are ignored.">
                    <input type="range" min={0.1} max={1} step={0.05} value={form.min_score} onChange={(e) => set('min_score', Number(e.target.value))} className="w-full accent-[#0066cc]" />
                </Field>
                <Field
                    label="Context words"
                    className="sm:col-span-2"
                    error={errors.context_words ?? Object.entries(errors).find(([k]) => k.startsWith('context_words.'))?.[1]}
                    hint="Single lower-case words, separated by commas, e.g. employee, emp"
                >
                    <input value={form.words} onChange={(e) => set('words', e.target.value)} className={fieldStyles.input} />
                </Field>
                <Field label="Description" error={errors.description} className="sm:col-span-2">
                    <input value={form.description} onChange={(e) => set('description', e.target.value)} maxLength={255} className={fieldStyles.input} />
                </Field>
                <label className="flex items-center gap-2 text-[13px] text-slate-700 sm:col-span-2">
                    <Toggle checked={form.is_enabled} onChange={(v) => set('is_enabled', v)} label="Detect this data type" /> Detect this data type
                </label>
            </div>
        </BaseModal>
    );
}
