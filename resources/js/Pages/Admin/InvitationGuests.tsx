import { Head, Link, router, useForm, usePage } from "@inertiajs/react";
import { ArrowDownRight, ArrowLeft, ArrowUpRight, Check, Download, Pencil, Plus, Search, Trash2, Upload, UsersRound, X } from "lucide-react";
import { useRef, useState, type FormEvent } from "react";
import { downloadXlsx } from "@/lib/xlsxExporter";

export type InvitationGuest = {
  id: number;
  name: string;
  salutation: string | null;
  checkedInAt: string | null;
  url: string;
};

type InvitationGuestRow = InvitationGuest & { deleteUrl: string };
type AttendanceFilter = "all" | "present" | "pending";

interface InvitationGuestsProps {
  guests: InvitationGuestRow[];
  storeUrl: string;
  importUrl: string;
  dashboardUrl: string;
}

const attendanceTime = new Intl.DateTimeFormat("id-ID", {
  timeZone: "Asia/Jakarta",
  dateStyle: "medium",
  timeStyle: "short",
});

const guestImportHeaders = ["Nama Tamu", "Kata Sapaan"];

const candles = [
  { bottom: "15%", height: "40%", body: "44%", rising: true },
  { bottom: "25%", height: "33%", body: "54%", rising: false },
  { bottom: "22%", height: "39%", body: "38%", rising: true },
  { bottom: "38%", height: "37%", body: "61%", rising: true },
  { bottom: "48%", height: "32%", body: "44%", rising: false },
  { bottom: "45%", height: "44%", body: "48%", rising: true },
];

function normalizeGuestSearch(value: string) {
  return value.toLocaleLowerCase("id-ID").normalize("NFD").replace(/\p{M}/gu, "");
}

function downloadGuestTemplate() {
  downloadXlsx({
    filename: "template-impor-tamu-undangan.xlsx",
    sheetName: "Tamu Undangan",
    headers: guestImportHeaders,
    rows: [
      ["Raka Pratama", "Bapak"],
      ["Nadia Putri", "Ibu"],
      ["Dimas Arya", ""],
    ],
    colWidths: [36, 26],
  });
}

export default function InvitationGuests({ guests, storeUrl, importUrl, dashboardUrl }: InvitationGuestsProps) {
  const { flash } = usePage<{ flash: { success: string | null } }>().props;
  const [query, setQuery] = useState("");
  const [attendanceFilter, setAttendanceFilter] = useState<AttendanceFilter>("all");
  const [editing, setEditing] = useState<InvitationGuest | null>(null);
  const [deleting, setDeleting] = useState(false);
  const [importOpen, setImportOpen] = useState(false);
  const nameInput = useRef<HTMLInputElement>(null);
  const searchInput = useRef<HTMLInputElement>(null);
  const importReader = useRef<FileReader | null>(null);
  const form = useForm({ name: "", salutation: "", present: false });
  const importForm = useForm({ file: "" });
  const searchTerms = normalizeGuestSearch(query).match(/\S+/g) ?? [];
  const hasFilters = searchTerms.length > 0 || attendanceFilter !== "all";
  const showResultCount = hasFilters && guests.length > 0;
  const visibleGuests = hasFilters ? guests.filter((guest) => {
    const guestStatus = guest.checkedInAt !== null ? "present" : "pending";
    if (attendanceFilter !== "all" && attendanceFilter !== guestStatus) return false;
    if (searchTerms.length === 0) return true;

    const displayName = normalizeGuestSearch(`${guest.salutation ?? ""} ${guest.name}`);
    return searchTerms.every((term) => displayName.includes(term));
  }) : guests;
  const presentCount = guests.filter((guest) => guest.checkedInAt !== null).length;
  const inputClass = "min-h-12 w-full rounded-lg border border-slate-700 bg-navy-950 px-3.5 text-sm text-slate-50 outline-none placeholder:text-slate-400";

  function editGuest(guest: InvitationGuest) {
    setEditing(guest);
    form.clearErrors();
    form.setData({ name: guest.name, salutation: guest.salutation ?? "", present: guest.checkedInAt !== null });
    nameInput.current?.focus();
  }

  function resetForm() {
    setEditing(null);
    form.resetAndClearErrors();
  }

  function saveGuest(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (form.processing || deleting) return;
    const options = { preserveScroll: true, onSuccess: resetForm };
    if (editing) {
      form.patch(editing.url, options);
    } else {
      form.post(storeUrl, options);
    }
  }

  function deleteGuest(guest: InvitationGuestRow) {
    if (form.processing || deleting) return;

    router.delete(guest.deleteUrl, {
      preserveScroll: true,
      onBefore: () => window.confirm(`Hapus tamu "${guest.name}" beserta data kehadirannya? Penghapusan ini permanen.`),
      onStart: () => setDeleting(true),
      onSuccess: () => {
        if (editing?.id === guest.id) resetForm();
      },
      onFinish: () => setDeleting(false),
    });
  }

  function exportGuests() {
    downloadXlsx({
      filename: "tamu-undangan.xlsx",
      sheetName: "Tamu Undangan",
      headers: [...guestImportHeaders, "Status Kehadiran", "Waktu Check-in (WIB)"],
      rows: visibleGuests.map(({ name, salutation, checkedInAt }) => [
        name,
        salutation ?? "",
        checkedInAt === null ? "Belum hadir" : "Hadir",
        checkedInAt === null ? "" : attendanceTime.format(new Date(checkedInAt)),
      ]),
      colWidths: [36, 26, 21, 27],
    });
  }

  function importGuests(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!importForm.data.file || importForm.processing) return;

    importForm.post(importUrl, {
      preserveScroll: true,
      onSuccess: () => {
        importForm.resetAndClearErrors();
        setImportOpen(false);
      },
    });
  }

  function selectImportFile(file: File | undefined) {
    importReader.current?.abort();
    importForm.setData("file", "");
    importForm.clearErrors("file");
    if (!file) return;
    if (!/\.xlsx$/i.test(file.name)) {
      importForm.setError("file", "Gunakan file Excel berformat .xlsx.");
      return;
    }
    if (file.size > 2 * 1024 * 1024) {
      importForm.setError("file", "Ukuran file Excel maksimal 2 MB.");
      return;
    }

    const reader = new FileReader();
    importReader.current = reader;
    reader.onload = () => {
      if (typeof reader.result === "string") {
        importForm.setData("file", reader.result.slice(reader.result.indexOf(",") + 1));
      }
    };
    reader.onerror = () => importForm.setError("file", "File Excel tidak dapat dibaca.");
    reader.readAsDataURL(file);
  }

  return (
    <main className="min-h-svh bg-navy-950 text-slate-100">
      <Head title="Tamu Undangan" />
      <div className="mx-auto max-w-6xl px-5 pb-14 pt-6 sm:px-8 lg:pt-9">
        <Link href={dashboardUrl} className="inline-flex min-h-11 items-center gap-2 text-sm font-medium text-slate-300 hover:text-gold-200">
          <ArrowLeft className="size-4" aria-hidden="true" /> Dashboard admin
        </Link>

        <header className="relative isolate mt-4 overflow-hidden rounded-2xl border border-navy-700 bg-navy-900 px-6 py-9 sm:px-9">
          <div aria-hidden="true" className="absolute inset-y-0 right-0 hidden w-[42%] sm:block">
            <div className="absolute inset-x-6 top-1/3 border-t border-navy-700/75" />
            <div className="absolute inset-x-6 top-2/3 border-t border-navy-700/75" />
            <div className="absolute inset-0 flex items-stretch justify-evenly px-7">
              {candles.map((candle) => (
                <div key={candle.bottom} className="relative w-6">
                  <span className={`absolute left-1/2 w-px -translate-x-1/2 ${candle.rising ? "bg-emerald-400/70" : "bg-gold-400/60"}`} style={{ bottom: candle.bottom, height: candle.height }}>
                    <span className={`absolute left-1/2 top-1/2 w-3 -translate-1/2 rounded-xs ${candle.rising ? "bg-emerald-400/75" : "bg-gold-400/75"}`} style={{ height: candle.body }} />
                  </span>
                </div>
              ))}
            </div>
          </div>
          <div className="relative max-w-lg">
            <p className="mb-3 font-mono text-xs font-semibold uppercase tracking-[0.18em] text-gold-200">The Next Market Opportunity</p>
            <h1 className="text-4xl font-bold tracking-tight text-white sm:text-5xl">Tamu undangan</h1>
            <p className="mt-3 text-sm text-slate-300 sm:text-base">Pilih nama tamu untuk membuka halaman check-in.</p>
          </div>
        </header>

        <dl className="mt-6 grid grid-cols-3 divide-x divide-navy-700 rounded-xl border border-navy-700 bg-navy-900">
          {[
            { label: "Total tamu", value: guests.length, color: "text-white" },
            { label: "Hadir", value: presentCount, color: "text-emerald-300" },
            { label: "Belum hadir", value: guests.length - presentCount, color: "text-gold-200" },
          ].map(({ label, value, color }) => (
            <div key={label} className="flex flex-col gap-1 px-3 py-4 sm:px-6">
              <dt className="text-xs font-medium text-slate-300 sm:text-sm">{label}</dt>
              <dd className={`font-mono text-2xl font-semibold tabular-nums sm:text-3xl ${color}`}>{value}</dd>
            </div>
          ))}
        </dl>

        <div role="status" className={flash.success ? "mt-6 flex items-center gap-2 rounded-lg border border-emerald-900 bg-emerald-950/50 px-4 py-3 text-sm text-emerald-200" : "sr-only"}>
          {flash.success && <><Check className="size-4 shrink-0" aria-hidden="true" /> {flash.success}</>}
        </div>

        <div className="mt-6 grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]">
          <section aria-labelledby="guest-list-title" className="min-w-0 overflow-hidden rounded-xl border border-navy-700 bg-navy-900">
            <div className="grid gap-3 border-b border-navy-700 p-4 sm:p-5">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 id="guest-list-title" className="text-lg font-semibold text-white">Daftar tamu</h2>
                <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
                  <a href="#guest-form" className="inline-flex min-h-11 items-center gap-1.5 text-sm font-semibold text-gold-200 hover:text-gold-100 lg:hidden">
                    {editing ? <Pencil className="size-4" aria-hidden="true" /> : <Plus className="size-4" aria-hidden="true" />}
                    {editing ? "Edit tamu" : "Tambah tamu"}
                  </a>
                  <button type="button" aria-expanded={importOpen} aria-controls="guest-import-form" disabled={importForm.processing}
                    onClick={() => {
                      importReader.current?.abort();
                      importForm.resetAndClearErrors();
                      setImportOpen(!importOpen);
                    }}
                    className="inline-flex min-h-11 items-center gap-2 rounded-lg border border-navy-600 px-3 text-sm font-semibold text-gold-100 enabled:hover:bg-navy-800 disabled:opacity-50">
                    <Upload className="size-4" aria-hidden="true" /> Impor Excel
                  </button>
                  <button type="button" onClick={exportGuests} disabled={visibleGuests.length === 0}
                    className="inline-flex min-h-11 items-center gap-2 rounded-lg border border-emerald-800 bg-emerald-950/50 px-3 text-sm font-semibold text-emerald-200 enabled:hover:bg-emerald-900/60 disabled:opacity-50">
                    <Download className="size-4" aria-hidden="true" /> Ekspor Excel
                  </button>
                </div>
              </div>
              {importOpen && (
                <form id="guest-import-form" onSubmit={importGuests} className="grid min-w-0 gap-3 rounded-lg border border-navy-700 bg-navy-950 p-4">
                  <div>
                    <div className="flex flex-wrap items-center justify-between gap-2">
                      <label htmlFor="guest-import-file" className="text-sm font-semibold text-white">File Excel</label>
                      <button type="button" onClick={downloadGuestTemplate}
                        className="inline-flex min-h-11 items-center gap-2 rounded-lg border border-navy-600 px-3 text-sm font-semibold text-gold-100 hover:bg-navy-800">
                        <Download className="size-4" aria-hidden="true" /> Unduh Template Excel
                      </button>
                    </div>
                    <p id="guest-import-help" className="mt-1 text-sm text-slate-300">
                      Ganti atau hapus baris contoh pada template sebelum impor. Gunakan lembar pertama dengan kolom <strong>Nama Tamu</strong> dan <strong>Kata Sapaan</strong> (opsional). Maksimal 1.000 tamu per file .xlsx berukuran 2 MB. Tamu baru berstatus Belum hadir.
                    </p>
                  </div>
                  <input id="guest-import-file" type="file" required accept=".xlsx" disabled={importForm.processing}
                    aria-invalid={Boolean(importForm.errors.file)}
                    aria-describedby={importForm.errors.file ? "guest-import-help guest-import-error" : "guest-import-help"}
                    className={`${inputClass} min-w-0 py-2 file:mr-3 file:rounded-md file:border-0 file:bg-navy-700 file:px-2.5 file:py-1.5 file:font-medium file:text-white`}
                    onChange={(event) => selectImportFile(event.target.files?.[0])} />
                  {importForm.errors.file && <p id="guest-import-error" role="alert" className="text-sm text-rose-300">{importForm.errors.file}</p>}
                  <button type="submit" disabled={!importForm.data.file || importForm.processing}
                    className="w-fit rounded-lg bg-gold-300 px-4 py-2.5 text-sm font-bold text-navy-950 enabled:hover:bg-gold-200 disabled:opacity-60">
                    {importForm.processing ? "Mengimpor…" : "Impor tamu"}
                  </button>
                </form>
              )}
              <div role="search" className="grid gap-2 sm:grid-cols-[minmax(0,1fr)_10rem]">
                <div className="relative">
                  <Search className="pointer-events-none absolute inset-y-0 left-3 my-auto size-4 text-slate-400" aria-hidden="true" />
                  <input ref={searchInput} aria-label="Cari nama tamu" type="search" value={query} onChange={(event) => setQuery(event.target.value)}
                    placeholder="Cari nama atau kata sapaan" className={`${inputClass} pr-12 pl-9 [&::-webkit-search-cancel-button]:appearance-none`} />
                  {query && (
                    <button type="button" aria-label="Kosongkan pencarian"
                      className="absolute inset-y-0 right-0.5 my-auto grid size-11 place-items-center rounded-md text-slate-300 hover:text-white"
                      onClick={() => {
                        setQuery("");
                        searchInput.current?.focus();
                      }}>
                      <X className="size-4" aria-hidden="true" />
                    </button>
                  )}
                </div>
                <select aria-label="Filter status kehadiran" className={inputClass} value={attendanceFilter}
                  onChange={(event) => setAttendanceFilter(event.target.value as AttendanceFilter)}>
                  <option value="all">Semua tamu</option>
                  <option value="present">Hadir</option>
                  <option value="pending">Belum hadir</option>
                </select>
              </div>
              <p role="status" className={showResultCount ? "text-sm text-slate-300" : "sr-only"}>
                {showResultCount && `${visibleGuests.length} dari ${guests.length} tamu`}
              </p>
            </div>
            {visibleGuests.length === 0 ? (
              <div className="flex flex-col items-center gap-2 px-5 py-10 text-center">
                <UsersRound className="mb-1 size-7 text-gold-200" aria-hidden="true" />
                <p className="font-semibold text-white">{guests.length ? "Tamu tidak ditemukan" : "Belum ada tamu"}</p>
                <p className="text-sm text-slate-300">{guests.length ? "Coba ubah pencarian atau filter kehadiran." : "Isi formulir Tambah tamu untuk memulai."}</p>
              </div>
            ) : (
              <ul className="divide-y divide-navy-700">
                {visibleGuests.map((guest) => (
                  <li key={guest.id} className="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-3 px-4 py-2 sm:grid-cols-[minmax(0,1fr)_9rem_auto] sm:px-5">
                    <Link href={guest.url} className="group flex min-h-11 min-w-0 items-center gap-2 font-semibold text-white hover:text-gold-200">
                      <span className="min-w-0 wrap-anywhere">{guest.name}</span>
                      <ArrowUpRight className="size-4 shrink-0 text-gold-200" aria-hidden="true" />
                    </Link>
                    <div className="col-start-1 row-start-2 pb-1 sm:col-start-2 sm:row-start-1 sm:pb-0">
                      <span className={`inline-flex items-center gap-1.5 text-xs font-semibold ${guest.checkedInAt ? "text-emerald-300" : "text-gold-200"}`}>
                        {guest.checkedInAt ? <Check className="size-3.5" aria-hidden="true" /> : <ArrowDownRight className="size-3.5" aria-hidden="true" />}
                        {guest.checkedInAt ? "Hadir" : "Belum hadir"}
                      </span>
                      {guest.checkedInAt && <time className="block text-xs text-slate-300" dateTime={guest.checkedInAt}>{attendanceTime.format(new Date(guest.checkedInAt))} WIB</time>}
                    </div>
                    <div className="col-start-2 row-start-1 row-span-2 flex items-center gap-2 sm:col-start-3 sm:row-span-1">
                      <button type="button" onClick={() => editGuest(guest)} disabled={form.processing || deleting} aria-label={`Edit ${guest.name}`}
                        className="flex size-11 items-center justify-center rounded-lg border border-navy-700 text-slate-200 hover:bg-navy-800 disabled:opacity-50">
                        <Pencil className="size-4" aria-hidden="true" />
                      </button>
                      <button type="button" onClick={() => deleteGuest(guest)} disabled={form.processing || deleting} aria-label={`Hapus ${guest.name}`}
                        className="flex size-11 items-center justify-center rounded-lg border border-rose-900/70 text-rose-300 hover:bg-rose-950/60 disabled:opacity-50">
                        <Trash2 className="size-4" aria-hidden="true" />
                      </button>
                    </div>
                  </li>
                ))}
              </ul>
            )}
          </section>

          <section id="guest-form" tabIndex={-1} aria-labelledby="guest-form-title" className="rounded-xl border border-navy-700 bg-navy-900 p-5">
            <h2 id="guest-form-title" className="text-lg font-semibold text-white">{editing ? "Edit tamu" : "Tambah tamu"}</h2>
            <form onSubmit={saveGuest} className="mt-4 grid gap-4">
              <div>
                <label htmlFor="invitation-guest-salutation" className="mb-1.5 block text-sm font-medium text-slate-200">Kata sapaan <span className="font-normal text-slate-400">(opsional)</span></label>
                <input id="invitation-guest-salutation" type="text" className={inputClass} value={form.data.salutation} maxLength={80}
                  placeholder="Contoh: Bapak, Ibu, atau Dr."
                  aria-invalid={Boolean(form.errors.salutation)} aria-describedby={form.errors.salutation ? "invitation-guest-salutation-error" : undefined}
                  onChange={(event) => form.setData("salutation", event.target.value)} />
                {form.errors.salutation && <p id="invitation-guest-salutation-error" role="alert" className="mt-2 text-sm text-rose-300">{form.errors.salutation}</p>}
              </div>
              <div>
                <label htmlFor="invitation-guest-name" className="mb-1.5 block text-sm font-medium text-slate-200">Nama tamu</label>
                <input ref={nameInput} id="invitation-guest-name" className={inputClass} value={form.data.name} required maxLength={160}
                  aria-invalid={Boolean(form.errors.name)} aria-describedby={form.errors.name ? "invitation-guest-name-error" : undefined}
                  onChange={(event) => form.setData("name", event.target.value)} />
                {form.errors.name && <p id="invitation-guest-name-error" role="alert" className="mt-2 text-sm text-rose-300">{form.errors.name}</p>}
              </div>
              <div>
                <label htmlFor="invitation-guest-status" className="mb-1.5 block text-sm font-medium text-slate-200">Status kehadiran</label>
                <select id="invitation-guest-status" className={inputClass} value={form.data.present ? "present" : "pending"}
                  aria-invalid={Boolean(form.errors.present)} aria-describedby={form.errors.present ? "invitation-guest-status-error" : undefined}
                  onChange={(event) => form.setData("present", event.target.value === "present")}>
                  <option value="pending">Belum hadir</option>
                  <option value="present">Hadir</option>
                </select>
                {form.errors.present && <p id="invitation-guest-status-error" role="alert" className="mt-2 text-sm text-rose-300">{form.errors.present}</p>}
              </div>
              <div className="flex gap-2">
                <button type="submit" disabled={form.processing || deleting} className="flex min-h-11 flex-1 items-center justify-center gap-2 rounded-lg bg-gold-300 px-3 text-sm font-bold text-navy-950 hover:bg-gold-200 disabled:opacity-60">
                  {editing ? <Check className="size-4" aria-hidden="true" /> : <Plus className="size-4" aria-hidden="true" />}
                  {form.processing ? "Menyimpan…" : editing ? "Simpan perubahan" : "Tambah tamu"}
                </button>
                {editing && <button type="button" onClick={resetForm} disabled={form.processing} className="min-h-11 rounded-lg border border-slate-700 px-3 text-sm text-slate-200 hover:bg-navy-800">Batal</button>}
              </div>
            </form>
          </section>
        </div>
      </div>
    </main>
  );
}
