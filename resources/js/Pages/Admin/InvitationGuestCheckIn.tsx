import { Head, Link, useHttp } from "@inertiajs/react";
import { ArrowLeft, Check, Fingerprint } from "lucide-react";
import { useEffect, useRef, useState } from "react";
import type { InvitationGuest } from "./InvitationGuests";

interface InvitationGuestCheckInProps {
  guest: InvitationGuest;
  checkInUrl: string;
  indexUrl: string;
}

const holdDuration = 2_000;

export default function InvitationGuestCheckIn({ guest, checkInUrl, indexUrl }: InvitationGuestCheckInProps) {
  const checkIn = useHttp<Record<string, never>, { checkedInAt: string | null }>();
  const [progress, setProgress] = useState(0);
  const [error, setError] = useState("");
  const hold = useRef<{ input: number | string; frame: number } | null>(null);
  const submitting = useRef(false);
  const checkedInAt = checkIn.response?.checkedInAt ?? guest.checkedInAt;
  const confirmed = checkedInAt !== null;

  function cancelHold() {
    if (!hold.current) return;
    cancelAnimationFrame(hold.current.frame);
    hold.current = null;
    setProgress(0);
  }

  useEffect(() => {
    window.addEventListener("blur", cancelHold);
    return () => {
      window.removeEventListener("blur", cancelHold);
      if (hold.current) {
        cancelAnimationFrame(hold.current.frame);
        hold.current = null;
      }
    };
  }, []);

  async function saveAttendance() {
    submitting.current = true;
    try {
      const result = await checkIn.post(checkInUrl);
      if (!result.checkedInAt) {
        setError("Kehadiran belum tercatat. Coba tahan lagi.");
        setProgress(0);
      }
    } catch {
      setError("Gagal menyimpan kehadiran. Coba tahan lagi.");
      setProgress(0);
    } finally {
      submitting.current = false;
    }
  }

  function startHold(input: number | string) {
    if (hold.current || submitting.current || confirmed) return;
    setError("");
    const startedAt = performance.now();

    function updateProgress(now: number) {
      if (!hold.current) return;
      const percent = Math.min(100, Math.floor((now - startedAt) * 100 / holdDuration));
      setProgress(percent);
      if (percent < 100) {
        hold.current.frame = requestAnimationFrame(updateProgress);
        return;
      }
      hold.current = null;
      void saveAttendance();
    }

    hold.current = { input, frame: requestAnimationFrame(updateProgress) };
  }

  const status = confirmed ? "Kehadiran terkonfirmasi" : checkIn.processing ? "Menyimpan kehadiran…" : "Menunggu check-in";
  const ringProgress = confirmed ? 100 : progress;

  return (
    <main className="flex min-h-svh flex-col bg-navy-950 text-slate-100">
      <Head title={`Check-in ${guest.name}`} />
      <div className="border-b border-navy-700">
        <nav aria-label="Navigasi check-in" className="mx-auto flex max-w-6xl flex-wrap items-center justify-between gap-x-6 px-5 py-3 sm:px-8">
          <Link href={indexUrl} className="inline-flex min-h-11 items-center gap-2 text-sm font-medium text-slate-300 hover:text-gold-200">
            <ArrowLeft className="size-4" aria-hidden="true" /> Daftar tamu
          </Link>
          <span className="font-mono text-xs uppercase tracking-[0.16em] text-gold-200">The Next Market Opportunity</span>
        </nav>
      </div>

      <div className="mx-auto flex w-full max-w-4xl flex-1 flex-col px-5 pb-8 pt-9 text-center sm:px-8 sm:pt-14">
        <header>
          <p className="mb-3 text-base font-medium text-slate-300 sm:text-lg">Selamat datang</p>
          <h1 className="text-4xl font-bold tracking-tight text-white wrap-anywhere sm:text-6xl">{guest.name}</h1>
        </header>

        <section aria-labelledby="check-in-title" className="my-auto flex flex-col items-center gap-4 py-9 sm:py-12">
          <h2 id="check-in-title" className="text-xl font-bold text-white">{confirmed ? "Check-in selesai" : "Konfirmasi kehadiran"}</h2>
          <p id="check-in-instructions" className="max-w-sm text-sm leading-relaxed text-slate-300 sm:text-base">
            {confirmed ? "Kehadiran kamu sudah tercatat di daftar tamu." : "Tekan dan tahan ikon sidik jari selama 2 detik."}
          </p>
          <div className="relative my-2 flex size-48 items-center justify-center rounded-full border border-navy-700 p-3 sm:size-56">
            <span aria-hidden="true" className={`absolute inset-2 rounded-full ${confirmed ? "text-emerald-400" : "text-gold-300"}`}
              style={{ background: `conic-gradient(currentColor ${ringProgress}%, var(--color-navy-700) 0)` }} />
            {confirmed ? (
              <div className="relative grid size-full place-content-center rounded-full bg-navy-900 text-emerald-300">
                <Check className="size-16 sm:size-20" aria-hidden="true" />
              </div>
            ) : (
              <button type="button" aria-label="Tahan untuk mengonfirmasi kehadiran" aria-describedby="check-in-instructions check-in-keyboard"
                disabled={checkIn.processing}
                className="relative flex size-full touch-none select-none flex-col items-center justify-center gap-2 rounded-full bg-navy-900 text-gold-200 hover:bg-navy-800 disabled:cursor-wait"
                onPointerDown={(event) => {
                  if (event.button !== 0 || !event.isPrimary || hold.current) return;
                  event.currentTarget.setPointerCapture(event.pointerId);
                  startHold(event.pointerId);
                }}
                onPointerMove={(event) => {
                  if (hold.current?.input !== event.pointerId) return;
                  const bounds = event.currentTarget.getBoundingClientRect();
                  if (event.clientX < bounds.left || event.clientX > bounds.right || event.clientY < bounds.top || event.clientY > bounds.bottom) {
                    cancelHold();
                  }
                }}
                onLostPointerCapture={(event) => { if (hold.current?.input === event.pointerId) cancelHold(); }}
                onPointerUp={(event) => { if (hold.current?.input === event.pointerId) cancelHold(); }}
                onPointerCancel={(event) => { if (hold.current?.input === event.pointerId) cancelHold(); }}
                onKeyDown={(event) => {
                  if (event.key !== " " && event.key !== "Enter") return;
                  event.preventDefault();
                  if (!event.repeat) startHold(event.key);
                }}
                onKeyUp={(event) => {
                  if (hold.current?.input !== event.key) return;
                  event.preventDefault();
                  cancelHold();
                }}
                onBlur={cancelHold}
                onContextMenu={(event) => event.preventDefault()}>
                <Fingerprint className="size-14 sm:size-16" aria-hidden="true" />
                <span className="font-mono text-xs font-semibold tabular-nums" aria-hidden="true">{progress ? `${progress}%` : "2 DETIK"}</span>
              </button>
            )}
          </div>
          <p role="status" className={`flex items-center gap-2 text-sm font-semibold ${confirmed ? "text-emerald-300" : "text-slate-200"}`}>
            <span aria-hidden="true" className={`size-2 rounded-full ${confirmed ? "bg-emerald-400" : "bg-gold-300"}`} />
            {status}
          </p>
          {error && <p role="alert" className="text-sm text-rose-300">{error}</p>}
          {!confirmed && <p id="check-in-keyboard" className="sr-only">Dengan keyboard, fokuskan tombol dan tahan Enter atau Spasi selama 2 detik.</p>}
        </section>

        <footer className="border-t border-navy-700 pt-4 text-sm text-slate-300">
          TPFx Surabaya
        </footer>
      </div>
    </main>
  );
}
