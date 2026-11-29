import { Head, Link, router } from '@inertiajs/react';
import { Check, Copy, Search, Send, Trash2 } from 'lucide-react';
import { useState } from 'react';
import Swal from 'sweetalert2';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { cn } from '@/lib/utils';
import {
    bulkDestroy,
    index as respondentsIndex,
    retrySend,
} from '@/routes/respondents';

type Respondent = {
    id: number;
    token: string;
    name: string | null;
    class_group: string;
    email: string;
    status: string;
    status_label: string;
    send_error: string | null;
    can_resend: boolean;
    behavior_status: string | null;
    behavior_label: string | null;
    device_type: string | null;
    sent_at: string | null;
    first_access_at: string | null;
    response_at: string | null;
    questionnaire_submitted_at: string | null;
};

type Paginator<T> = {
    data: T[];
    links: { url: string | null; label: string; active: boolean }[];
    total: number;
    from: number | null;
    to: number | null;
};

type Option = { value: string; label: string };

type Props = {
    respondents: Paginator<Respondent>;
    filters: { class_group?: string; status?: string; search?: string };
    classGroups: string[];
    statuses: Option[];
    behaviorStatuses: Option[];
    unsentCount: number;
};

const behaviorVariant: Record<
    string,
    'default' | 'secondary' | 'destructive' | 'outline'
> = {
    berisiko: 'destructive',
    waspada: 'default',
    netral: 'secondary',
    tidak_merespons: 'outline',
};

const statusBadgeClass: Record<string, string> = {
    sent: 'border-blue-500 bg-blue-50 text-blue-700 dark:bg-blue-900/50 dark:text-blue-400',
    clicked:
        'border-yellow-500 bg-yellow-50 text-yellow-700 dark:bg-yellow-900/50 dark:text-yellow-400',
    completed_behavior:
        'border-orange-500 bg-orange-50 text-orange-700 dark:bg-orange-900/50 dark:text-orange-400',
    completed_questionnaire:
        'border-teal-500 bg-teal-50 text-teal-700 dark:bg-teal-900/50 dark:text-teal-400',
    finished:
        'border-emerald-500 bg-emerald-50 text-emerald-700 dark:bg-emerald-900/50 dark:text-emerald-400',
};

const ALL = 'all';

function fmt(iso: string | null): string {
    if (!iso) {
        return '—';
    }

    return new Date(iso).toLocaleString('id-ID', {
        dateStyle: 'short',
        timeStyle: 'short',
    });
}

export default function RespondentsIndex({
    respondents,
    filters,
    classGroups,
    statuses,
    behaviorStatuses,
    unsentCount,
}: Props) {
    const applyFilter = (patch: Record<string, string | undefined>) => {
        const next = { ...filters, ...patch };
        const query = Object.fromEntries(
            Object.entries(next).filter(([, v]) => v && v !== ALL),
        );
        router.get(respondentsIndex().url, query, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    const behaviorLabel = (value: string | null) =>
        behaviorStatuses.find((b) => b.value === value)?.label ?? value;

    const [copiedToken, setCopiedToken] = useState<string | null>(null);

    const copyToken = async (token: string) => {
        try {
            await navigator.clipboard.writeText(token);
            setCopiedToken(token);
            window.setTimeout(() => {
                setCopiedToken((current) =>
                    current === token ? null : current,
                );
            }, 2000);
        } catch (error) {
            console.warn('Copy failed', error);
        }
    };

    const [selectedIds, setSelectedIds] = useState<number[]>([]);
    const allSelected =
        respondents.data.length > 0 &&
        respondents.data.every((r) => selectedIds.includes(r.id));

    const toggleAll = () => {
        setSelectedIds(allSelected ? [] : respondents.data.map((r) => r.id));
    };

    const toggleOne = (id: number) => {
        setSelectedIds((prev) =>
            prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id],
        );
    };

    const [sending, setSending] = useState(false);
    const resendableIds = respondents.data
        .filter((r) => r.can_resend && selectedIds.includes(r.id))
        .map((r) => r.id);

    const resend = (ids: number[]) => {
        const isDark = document.documentElement.classList.contains('dark');

        Swal.fire({
            title: `Kirim ulang ke ${ids.length} responden?`,
            text: 'Jika keterangannya "belum ada kepastian", cek dulu folder Terkirim Gmail atau riwayat Fonnte agar pesan tidak terkirim dua kali.',
            icon: 'question',
            showCancelButton: true,
            background: isDark ? '#18181b' : '#ffffff',
            color: isDark ? '#f8fafc' : '#0f172a',
            confirmButtonColor: '#059669',
            cancelButtonColor: isDark ? '#334155' : '#64748b',
            confirmButtonText: 'Ya, Kirim',
            cancelButtonText: 'Batal',
        }).then((res) => {
            if (res.isConfirmed) {
                router.post(
                    retrySend.url(),
                    { ids },
                    {
                        preserveScroll: true,
                        onStart: () => setSending(true),
                        onSuccess: () => setSelectedIds([]),
                        onFinish: () => setSending(false),
                    },
                );
            }
        });
    };

    const confirmAndDelete = (
        title: string,
        text: string,
        onConfirm: () => void,
    ) => {
        const isDark = document.documentElement.classList.contains('dark');

        Swal.fire({
            title,
            text,
            icon: 'warning',
            showCancelButton: true,
            background: isDark ? '#18181b' : '#ffffff',
            color: isDark ? '#f8fafc' : '#0f172a',
            confirmButtonColor: '#ef4444',
            cancelButtonColor: isDark ? '#334155' : '#64748b',
            confirmButtonText: 'Ya, Hapus',
            cancelButtonText: 'Batal',
        }).then((res) => {
            if (res.isConfirmed) {
                onConfirm();
            }
        });
    };

    const deleteSelected = () => {
        confirmAndDelete(
            `Hapus ${selectedIds.length} Responden?`,
            'Semua riwayat simulasi dan log aksi untuk responden yang dipilih akan terhapus.',
            () =>
                router.delete(bulkDestroy.url(), {
                    data: { ids: selectedIds },
                    onSuccess: () => setSelectedIds([]),
                }),
        );
    };

    return (
        <>
            <Head title="Data Responden" />
            <div className="flex flex-col gap-4 p-4">
                <Card>
                    <CardContent className="flex flex-wrap gap-3 p-4">
                        <div className="relative min-w-56 flex-1">
                            <Search className="absolute top-2.5 left-2.5 size-4 text-muted-foreground" />
                            <Input
                                placeholder="Cari nama, email, token…"
                                className="pl-8"
                                defaultValue={filters.search ?? ''}
                                onKeyDown={(e) => {
                                    if (e.key === 'Enter') {
                                        applyFilter({
                                            search: e.currentTarget.value,
                                        });
                                    }
                                }}
                            />
                        </div>
                        <Select
                            value={filters.class_group ?? ALL}
                            onValueChange={(v) =>
                                applyFilter({ class_group: v })
                            }
                        >
                            <SelectTrigger className="w-44">
                                <SelectValue placeholder="Semua kelas" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value={ALL}>Semua kelas</SelectItem>
                                {classGroups.map((c) => (
                                    <SelectItem key={c} value={c}>
                                        {c}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <Select
                            value={filters.status ?? ALL}
                            onValueChange={(v) => applyFilter({ status: v })}
                        >
                            <SelectTrigger className="w-48">
                                <SelectValue placeholder="Semua status" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value={ALL}>
                                    Semua status
                                </SelectItem>
                                {statuses.map((s) => (
                                    <SelectItem key={s.value} value={s.value}>
                                        {s.label}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </CardContent>
                </Card>

                {unsentCount > 0 && (
                    <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-amber-200 bg-amber-50 px-4 py-2 text-sm dark:border-amber-900/50 dark:bg-amber-950/20">
                        <span className="text-amber-800 dark:text-amber-300">
                            {unsentCount} responden belum terkirim.
                        </span>
                        <Button
                            variant="outline"
                            size="sm"
                            onClick={() => applyFilter({ status: 'pending' })}
                        >
                            Tampilkan
                        </Button>
                    </div>
                )}

                {selectedIds.length > 0 && (
                    <div className="flex items-center justify-between rounded-lg border border-red-200 bg-red-50 px-4 py-2 text-sm dark:border-red-900/50 dark:bg-red-950/20">
                        <span className="text-red-700 dark:text-red-400">
                            {selectedIds.length} responden dipilih
                        </span>
                        <div className="flex gap-2">
                            {resendableIds.length > 0 && (
                                <Button
                                    size="sm"
                                    disabled={sending}
                                    onClick={() => resend(resendableIds)}
                                >
                                    <Send className="size-4" />
                                    Kirim Ulang ({resendableIds.length})
                                </Button>
                            )}
                            <Button
                                variant="destructive"
                                size="sm"
                                onClick={deleteSelected}
                            >
                                <Trash2 className="size-4" />
                                Hapus yang Dipilih
                            </Button>
                        </div>
                    </div>
                )}

                <Card>
                    <CardContent className="p-0">
                        <div className="overflow-x-auto">
                            <table className="w-full text-sm">
                                <thead className="border-b bg-muted/50 text-left text-muted-foreground">
                                    <tr>
                                        <th className="w-10 p-3">
                                            <input
                                                type="checkbox"
                                                checked={allSelected}
                                                onChange={toggleAll}
                                                aria-label="Pilih semua"
                                            />
                                        </th>
                                        <th className="p-3 font-medium">
                                            Responden
                                        </th>
                                        <th className="p-3 font-medium">
                                            Email
                                        </th>
                                        <th className="p-3 font-medium">
                                            Kelas
                                        </th>
                                        <th className="p-3 font-medium">
                                            Status
                                        </th>
                                        <th className="p-3 font-medium">
                                            Perilaku
                                        </th>
                                        <th className="p-3 font-medium">
                                            Perangkat
                                        </th>
                                        <th className="p-3 font-medium">
                                            Dikirim
                                        </th>
                                        <th className="p-3 font-medium">
                                            Klik
                                        </th>
                                        <th className="p-3 font-medium">
                                            Respon
                                        </th>
                                        <th className="p-3 font-medium">
                                            Submit Kuesioner
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {respondents.data.map((r) => (
                                        <tr
                                            key={r.id}
                                            className="border-b last:border-0 hover:bg-muted/30"
                                        >
                                            <td className="p-3">
                                                <input
                                                    type="checkbox"
                                                    checked={selectedIds.includes(
                                                        r.id,
                                                    )}
                                                    onChange={() =>
                                                        toggleOne(r.id)
                                                    }
                                                    aria-label={`Pilih ${r.name ?? r.email}`}
                                                />
                                            </td>
                                            <td className="p-3">
                                                <div className="font-medium">
                                                    {r.name ?? r.email}
                                                </div>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        copyToken(r.token)
                                                    }
                                                    title={r.token}
                                                    className={cn(
                                                        'inline-flex items-center gap-1 font-mono text-xs break-all transition-colors',
                                                        copiedToken === r.token
                                                            ? 'text-green-600 dark:text-green-500'
                                                            : 'text-muted-foreground hover:text-foreground',
                                                    )}
                                                >
                                                    {copiedToken === r.token ? (
                                                        <Check className="size-3 shrink-0" />
                                                    ) : (
                                                        <Copy className="size-3 shrink-0" />
                                                    )}
                                                    {r.token}
                                                </button>
                                            </td>
                                            <td className="p-3">{r.email}</td>
                                            <td className="p-3">
                                                {r.class_group}
                                            </td>
                                            <td className="p-3">
                                                <Badge
                                                    variant="outline"
                                                    className={
                                                        statusBadgeClass[
                                                            r.status
                                                        ]
                                                    }
                                                >
                                                    {r.status_label}
                                                </Badge>
                                                {r.send_error && (
                                                    <p className="mt-1 max-w-xs min-w-52 text-xs text-red-600 dark:text-red-400">
                                                        {r.send_error}
                                                    </p>
                                                )}
                                                {r.can_resend && (
                                                    <Button
                                                        size="sm"
                                                        variant="outline"
                                                        className="mt-2"
                                                        disabled={sending}
                                                        onClick={() =>
                                                            resend([r.id])
                                                        }
                                                    >
                                                        <Send className="size-4" />
                                                        Kirim Ulang
                                                    </Button>
                                                )}
                                            </td>
                                            <td className="p-3">
                                                {r.behavior_status ? (
                                                    <Badge
                                                        variant={
                                                            behaviorVariant[
                                                                r
                                                                    .behavior_status
                                                            ] ?? 'outline'
                                                        }
                                                    >
                                                        {behaviorLabel(
                                                            r.behavior_status,
                                                        )}
                                                    </Badge>
                                                ) : (
                                                    <span className="text-muted-foreground">
                                                        —
                                                    </span>
                                                )}
                                            </td>
                                            <td className="p-3 capitalize">
                                                {r.device_type ?? '—'}
                                            </td>
                                            <td className="p-3 text-muted-foreground">
                                                {fmt(r.sent_at)}
                                            </td>
                                            <td className="p-3 text-muted-foreground">
                                                {fmt(r.first_access_at)}
                                            </td>
                                            <td className="p-3 text-muted-foreground">
                                                {fmt(r.response_at)}
                                            </td>
                                            <td className="p-3 text-muted-foreground">
                                                {fmt(
                                                    r.questionnaire_submitted_at,
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                    {respondents.data.length === 0 && (
                                        <tr>
                                            <td
                                                colSpan={11}
                                                className="p-8 text-center text-muted-foreground"
                                            >
                                                Belum ada data responden.
                                            </td>
                                        </tr>
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </CardContent>
                </Card>

                <div className="flex items-center justify-between text-sm text-muted-foreground">
                    <span>
                        Menampilkan {respondents.from ?? 0}–
                        {respondents.to ?? 0} dari {respondents.total}
                    </span>
                    <div className="flex flex-wrap gap-1">
                        {respondents.links.map((link, i) => (
                            <Link
                                key={i}
                                href={link.url ?? '#'}
                                preserveScroll
                                preserveState
                                className={`rounded-md px-3 py-1 ${
                                    link.active
                                        ? 'bg-primary text-primary-foreground'
                                        : link.url
                                          ? 'hover:bg-accent'
                                          : 'pointer-events-none opacity-40'
                                }`}
                                dangerouslySetInnerHTML={{ __html: link.label }}
                            />
                        ))}
                    </div>
                </div>
            </div>
        </>
    );
}

RespondentsIndex.layout = {
    breadcrumbs: [{ title: 'Data Responden', href: respondentsIndex() }],
};
