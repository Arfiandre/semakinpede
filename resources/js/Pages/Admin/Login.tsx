import { useEffect, useState } from "react";
import { router, Head } from "@inertiajs/react";
import AdminLoginForm from "@/components/admin/AdminLoginForm";

export default function AdminLoginPage() {
  const [mounted, setMounted] = useState(false);

  useEffect(() => {
    setMounted(true);
  }, []);

  if (!mounted) {
    return (
      <div className="min-h-screen bg-slate-950 flex flex-col items-center justify-center p-4">
        <Head title="Gerbang Akses Superadmin" />
        <div className="w-10 h-10 border-2 border-amber-500 border-t-transparent rounded-full animate-spin mb-4" />
        <p className="text-xs font-semibold text-slate-400 tracking-wider uppercase font-mono">
          Memuat Gerbang Akses Superadmin...
        </p>
      </div>
    );
  }

  return (
    <>
      <Head title="Login Superadmin - Semakin Pede" />
      <AdminLoginForm
        onSuccess={(redirect) => {
          const destination = new URL(redirect || "/admin", window.location.origin);
          const target = destination.origin === window.location.origin ? destination.pathname + destination.search : "/admin";
          router.visit(target, { replace: true });
        }}
      />
    </>
  );
}
