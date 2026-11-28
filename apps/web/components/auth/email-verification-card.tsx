"use client";

import { useEffect, useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { toast } from "sonner";
import { AlertCircle, Check, CircleHelp, Loader2 } from "lucide-react";
import { Card } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Popover, PopoverContent, PopoverTrigger } from "@/components/ui/popover";
import { authApi, type EmailVerificationStatus } from "@/lib/api-auth";
import {
  FALLBACK_RESEND_GUARD_SECONDS,
  apiStatus,
  isNetworkError,
  retryAfterFromError,
  type ApiError,
} from "@/lib/api-errors";
import { formatCountdown, secondsUntil } from "@/lib/countdown";

const STATUS_KEY = ["auth", "email-verification"] as const;

const TOO_MANY = "Demasiados intentos. Espera un momento antes de reintentar.";

function errorMessage(error: unknown, fallback: string): string {
  if (isNetworkError(error)) return "No hay conexión. Revisa tu red e inténtalo de nuevo.";
  const data = (error as ApiError).response?.data;
  return data?.errors?.code?.[0] ?? data?.errors?.email?.[0] ?? data?.message ?? fallback;
}

export function EmailVerificationCard({ email, hasPassword }: { email: string; hasPassword: boolean }) {
  const queryClient = useQueryClient();
  const [code, setCode] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [focusCode, setFocusCode] = useState(false);
  const [guardUntil, setGuardUntil] = useState(0);
  const [now, setNow] = useState(() => Date.now());

  const statusQuery = useQuery({
    queryKey: STATUS_KEY,
    queryFn: authApi.emailVerificationStatus,
  });
  const status = statusQuery.data;
  const fetchedAt = statusQuery.dataUpdatedAt;
  const clock = Math.max(now, fetchedAt);

  const serverResendLeft = status ? secondsUntil(fetchedAt + status.retry_after_seconds * 1000, clock) : 0;
  const resendLeft = Math.max(serverResendLeft, secondsUntil(guardUntil, clock));
  const expiresLeft = status?.code_active ? secondsUntil(fetchedAt + status.expires_in_seconds * 1000, clock) : 0;
  const ticking = resendLeft > 0 || expiresLeft > 0;
  const codeActive = Boolean(status?.code_active);
  const limitReached = Boolean(status && status.sends_remaining === 0 && resendLeft > 0);
  const alreadyVerified = Boolean(status?.is_email_verified);

  useEffect(() => {
    if (!ticking) return;
    const id = setInterval(() => setNow(Date.now()), 1000);
    return () => clearInterval(id);
  }, [ticking]);

  useEffect(() => {
    if (alreadyVerified) queryClient.invalidateQueries({ queryKey: ["auth", "user"] });
  }, [alreadyVerified, queryClient]);

  const send = useMutation({
    mutationFn: authApi.sendEmailVerification,
    onSuccess: (data) => {
      queryClient.setQueryData<EmailVerificationStatus>(STATUS_KEY, data);
      setError(null);
      setCode("");
      if (data.is_email_verified) return;
      setFocusCode(true);
      toast.success(codeActive ? "Te enviamos un código nuevo." : "Código enviado. Revisa tu correo.");
    },
    onError: (e: unknown) => {
      if (apiStatus(e) === 429) {
        const data = (e as ApiError).response?.data;
        const fromService = typeof data?.retry_after_seconds === "number";
        const wait = retryAfterFromError(e) ?? FALLBACK_RESEND_GUARD_SECONDS;
        setNow(Date.now());
        setGuardUntil(Date.now() + wait * 1000);
        setError(null);
        toast.info(fromService && data?.message ? data.message : TOO_MANY);
        queryClient.invalidateQueries({ queryKey: STATUS_KEY });
        return;
      }
      setError(errorMessage(e, "No pudimos enviar el código. Inténtalo de nuevo."));
      queryClient.invalidateQueries({ queryKey: STATUS_KEY });
    },
  });

  const verify = useMutation({
    mutationFn: () => authApi.verifyEmail(code),
    onSuccess: () => {
      setCode("");
      setError(null);
      queryClient.invalidateQueries({ queryKey: ["auth"] });
      toast.success("Correo verificado.");
    },
    onError: (e: unknown) => {
      setError(apiStatus(e) === 429 ? TOO_MANY : errorMessage(e, "Código incorrecto o expirado."));
      queryClient.invalidateQueries({ queryKey: STATUS_KEY });
    },
  });

  const sendLabel = (idle: string, waiting: string) => {
    if (send.isPending) return <Loader2 className="h-3 w-3 animate-spin" />;
    return resendLeft > 0 ? `${waiting} ${formatCountdown(resendLeft)}` : idle;
  };

  return (
    <Card id="verificar-correo" className="scroll-mt-24 border-amber-500/40 bg-amber-500/5 p-4">
      <div className="flex items-start gap-3">
        <AlertCircle className="mt-0.5 h-5 w-5 shrink-0 text-amber-500" />
        <div className="min-w-0 flex-1">
          <div className="flex items-center gap-1">
            <p className="text-sm font-medium">Verifica tu correo electrónico</p>
            <VerificationHelp hasPassword={hasPassword} />
          </div>
          <p className="mt-1 text-xs text-muted-foreground">
            Tu correo aún no está verificado. Verifícalo para poder publicar obras y recibir notificaciones.
          </p>

          {codeActive ? (
            <form
              className="mt-3 space-y-2"
              onSubmit={(e) => {
                e.preventDefault();
                if (code.length === 6 && !verify.isPending) verify.mutate();
              }}
            >
              <p className="text-xs text-muted-foreground">
                Enviamos un código de 6 dígitos a <span className="break-all font-medium text-foreground">{email}</span>.
              </p>
              <div className="flex flex-wrap items-center gap-2">
                <input
                  type="text"
                  value={code}
                  onChange={(e) => { setCode(e.target.value.replace(/\D/g, "").slice(0, 6)); setError(null); }}
                  placeholder="000000"
                  inputMode="numeric"
                  autoComplete="one-time-code"
                  autoFocus={focusCode}
                  aria-label="Código de verificación de 6 dígitos"
                  className="h-9 w-32 rounded-md border border-border/60 bg-background px-3 text-center text-sm tracking-[0.3em] outline-none focus-visible:border-primary/50 focus-visible:ring-2 focus-visible:ring-primary/30"
                />
                <Button type="submit" size="sm" disabled={code.length !== 6 || verify.isPending}>
                  {verify.isPending ? <Loader2 className="h-3 w-3 animate-spin" /> : "Verificar"}
                </Button>
                <Button
                  type="button"
                  size="sm"
                  variant="outline"
                  onClick={() => send.mutate()}
                  disabled={send.isPending || resendLeft > 0}
                >
                  {sendLabel("Reenviar código", "Reenviar en")}
                </Button>
              </div>
              <p className="text-[11px] text-muted-foreground">
                {expiresLeft > 0
                  ? `El código caduca en ${formatCountdown(expiresLeft)}. Si no lo ves, revisa tu carpeta de spam.`
                  : "El código caducó. Pide uno nuevo."}
              </p>
            </form>
          ) : (
            <Button
              size="sm"
              className="mt-3"
              onClick={() => send.mutate()}
              disabled={send.isPending || statusQuery.isPending || resendLeft > 0}
            >
              {sendLabel("Enviarme código", "Espera")}
            </Button>
          )}

          {limitReached && (
            <p className="mt-2 text-[11px] text-amber-600 dark:text-amber-500">
              Llegaste al límite de códigos por ahora. Podrás pedir otro en {formatCountdown(resendLeft)}.
            </p>
          )}
          {error && <p role="alert" className="mt-2 text-xs text-destructive">{error}</p>}
        </div>
      </div>
    </Card>
  );
}

function VerificationHelp({ hasPassword }: { hasPassword: boolean }) {
  const benefits = [
    "Publicar tus obras en CharBook.",
    "Activar la verificación en dos pasos por correo.",
    ...(hasPassword ? [] : ["Crear una contraseña para entrar también sin Google."]),
  ];

  return (
    <Popover>
      <PopoverTrigger asChild>
        <button
          type="button"
          aria-label="¿Para qué sirve verificar tu correo?"
          className="-my-1 inline-flex h-6 w-6 items-center justify-center rounded-full text-muted-foreground transition-colors hover:text-amber-500 focus-visible:text-amber-500 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-amber-500/40 data-[state=open]:text-amber-500"
        >
          <CircleHelp className="h-3.5 w-3.5" />
        </button>
      </PopoverTrigger>
      <PopoverContent align="start" className="text-xs">
        <p className="text-sm font-medium">¿Para qué sirve verificar tu correo?</p>
        <p className="mt-1.5 text-muted-foreground">
          Confirma que esta dirección es tuya y que nuestros correos te llegan. Al verificarla podrás:
        </p>
        <ul className="mt-2 space-y-1.5">
          {benefits.map((item) => (
            <li key={item} className="flex gap-2">
              <Check className="mt-0.5 h-3.5 w-3.5 shrink-0 text-amber-500" />
              <span>{item}</span>
            </li>
          ))}
        </ul>
        <p className="mt-2.5 text-muted-foreground">Solo tienes que hacerlo una vez.</p>
      </PopoverContent>
    </Popover>
  );
}
