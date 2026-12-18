import { Head, Link, useHttp } from "@inertiajs/react";
import { ArrowLeft, Check, Fingerprint } from "lucide-react";
import { useEffect, useRef, useState } from "react";
import type { InvitationGuest } from "./InvitationGuests";
import "./invitation-guest-check-in.css";

interface InvitationGuestCheckInProps {
  guest: InvitationGuest;
  checkInUrl: string;
  indexUrl: string;
}

const holdDuration = 1_500;
const holdLabel = `${new Intl.NumberFormat("id-ID").format(holdDuration / 1_000)} detik`;

const salutations = new Map([
  ["bapak/ibu", "Bapak/Ibu"],
  ["bapak", "Bapak"],
  ["pak", "Bapak"],
  ["bpk", "Bapak"],
  ["ibu", "Ibu"],
  ["bu", "Ibu"],
  ["sdr", "Sdr."],
  ["sdri", "Sdri."],
  ["mr", "Mr."],
  ["mrs", "Mrs."],
  ["ms", "Ms."],
]);

const welcomeCandles = [
  { bottom: 4, height: 19 },
  { bottom: 12, height: 24 },
  { bottom: 8, height: 26 },
  { bottom: 20, height: 24 },
  { bottom: 28, height: 30 },
  { bottom: 23, height: 26 },
  { bottom: 38, height: 29 },
  { bottom: 50, height: 36 },
  { bottom: 63, height: 32 },
];

function addressedName(name: string) {
  const trimmed = name.trim();
  const [firstWord] = trimmed.split(/\s+/, 1);
  const salutation = salutations.get(firstWord.toLocaleLowerCase("id-ID").replace(/\.$/, ""));

  return salutation ? `${salutation}${trimmed.slice(firstWord.length)}` : `Bapak/Ibu ${trimmed}`;
}

function GuestWelcome({ name }: { name: string }) {
  return (
    <section aria-labelledby="check-in-title" className="guest-welcome relative isolate my-auto overflow-hidden rounded-3xl border border-gold-400/35 px-5 py-12 sm:px-12 sm:py-16">
      <div aria-hidden="true" className="guest-welcome-chart pointer-events-none absolute inset-x-0 bottom-0 h-[72%]">
        {welcomeCandles.map(({ bottom, height }, index) => (
          <span key={bottom} className="guest-welcome-candle absolute w-px bg-gold-200/70"
            style={{ left: `${10 + index * 10}%`, bottom: `${bottom}%`, height: `${height}%`, animationDelay: `${120 + index * 45}ms` }}>
            <span className="absolute inset-y-1/4 left-1/2 w-2.5 -translate-x-1/2 rounded-xs bg-gold-300/70 sm:w-4" />
          </span>
        ))}
      </div>
      <div aria-hidden="true" className="guest-welcome-sweep pointer-events-none absolute inset-0" />
      <div aria-hidden="true" className="guest-welcome-medal relative mx-auto grid size-20 place-items-center rounded-full border border-gold-300/65 bg-navy-950 text-gold-100 sm:size-24">
        <span className="guest-welcome-halo absolute inset-0 rounded-full border border-gold-300/80" />
        <span className="absolute inset-1.5 rounded-full border border-gold-300/30" />
        <Check className="size-9 sm:size-11" strokeWidth={1.5} />
      </div>
      <h1 id="check-in-title" className="mt-7">
        <span className="guest-welcome-reveal block text-xl font-medium text-gold-100 sm:text-2xl">Selamat datang</span>{" "}
        <span className="guest-welcome-reveal guest-welcome-name mt-2 block font-serif text-[clamp(2rem,7vw,4.25rem)] leading-[1.08] text-cream wrap-anywhere">{name}</span>
      </h1>
      <p className="guest-welcome-reveal guest-welcome-message mt-5 text-base text-gold-50/90 sm:text-xl">Selamat menikmati acara</p>
      <p aria-hidden="true" className="guest-welcome-reveal guest-welcome-status mx-auto mt-8 flex w-fit items-center gap-2 rounded-full border border-gold-300/30 bg-navy-950/90 px-4 py-2 text-xs font-semibold text-gold-100">
        <span className="size-1.5 rounded-full bg-gold-300" />
        Kehadiran terkonfirmasi
      </p>
    </section>
  );
}

export default function InvitationGuestCheckIn({ guest, checkInUrl, indexUrl }: InvitationGuestCheckInProps) {
  const checkIn = useHttp<Record<string, never>, { checkedInAt: string | null }>();
  const [progress, setProgress] = useState(0);
  const [error, setError] = useState("");
  const hold = useRef<{ input: number | string; frame: number } | null>(null);
  const submitting = useRef(false);
  const checkedInAt = checkIn.response?.checkedInAt ?? guest.checkedInAt;
  const confirmed = checkedInAt !== null;
  const displayName = addressedName(guest.name);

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
        <p role="status" className="sr-only">{status}{confirmed && `. Selamat datang ${displayName}. Selamat menikmati acara.`}</p>
        {confirmed ? (
          <GuestWelcome name={displayName} />
        ) : (
          <>
            <header>
              <h1>
                <span className="mb-3 block text-base font-medium text-slate-300 sm:text-lg">Selamat datang</span>{" "}
                <span className="block text-4xl font-bold tracking-tight text-white wrap-anywhere sm:text-6xl">{displayName}</span>
              </h1>
            </header>

            <section aria-labelledby="check-in-title" className="my-auto flex flex-col items-center gap-4 py-9 sm:py-12">
              <h2 id="check-in-title" className="text-xl font-bold text-white">Konfirmasi kehadiran</h2>
              <p id="check-in-instructions" className="max-w-sm text-sm leading-relaxed text-slate-300 sm:text-base">
                Tekan dan tahan ikon sidik jari selama {holdLabel}.
              </p>
              <div className="relative my-2 flex size-48 items-center justify-center rounded-full border border-navy-700 p-3 sm:size-56">
                <span aria-hidden="true" className="absolute inset-2 rounded-full text-gold-300"
                  style={{ background: `conic-gradient(currentColor ${progress}%, var(--color-navy-700) 0)` }} />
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
                  <span className="font-mono text-xs font-semibold uppercase tabular-nums" aria-hidden="true">{progress ? `${progress}%` : holdLabel}</span>
                </button>
              </div>
              <p aria-hidden="true" className="flex items-center gap-2 text-sm font-semibold text-slate-200">
                <span className="size-2 rounded-full bg-gold-300" />
                {status}
              </p>
              {error && <p role="alert" className="text-sm text-rose-300">{error}</p>}
              <p id="check-in-keyboard" className="sr-only">Dengan keyboard, fokuskan tombol dan tahan Enter atau Spasi selama {holdLabel}.</p>
            </section>
          </>
        )}

        <footer className="mt-6 border-t border-navy-700 pt-4 text-sm text-slate-300">
          TPFx Surabaya
        </footer>
      </div>
    </main>
  );
}
