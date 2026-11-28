"use client";

import { useState, type FormEvent, type ReactNode } from "react";
import { useSearchParams } from "next/navigation";
import { CheckCircle2, Loader2 } from "lucide-react";
import { Button } from "@/components/ui/button";
import { apiClient } from "@/lib/api-client";

type ApiError = { response?: { status?: number; data?: { message?: string; errors?: Record<string, string[]> } } };
type Errors = Record<string, string>;

const inputCls = "mt-1 h-10 w-full rounded-md border border-border/60 bg-background px-3 text-sm outline-none focus-visible:border-primary/60 focus-visible:ring-2 focus-visible:ring-primary/30";
const areaCls = "mt-1 min-h-28 w-full rounded-md border border-border/60 bg-background px-3 py-2 text-sm outline-none focus-visible:border-primary/60 focus-visible:ring-2 focus-visible:ring-primary/30";

function readErrors(e: unknown): { errors: Errors; message: string } {
  const apiError = e as ApiError;
  const errors: Errors = {};
  for (const [key, list] of Object.entries(apiError.response?.data?.errors ?? {})) errors[key] = list[0];
  const message = apiError.response?.status === 429
    ? "Enviaste varios formularios seguidos. Espera una hora e inténtalo de nuevo."
    : apiError.response?.data?.message ?? "No se pudo enviar. Revisa los campos e inténtalo de nuevo.";
  return { errors, message };
}

function Field({ id, label, error, hint, children }: { id: string; label: string; error?: string; hint?: string; children: ReactNode }) {
  return (
    <div>
      <label htmlFor={id} className="text-sm font-medium">{label}</label>
      {children}
      {hint && <p id={`${id}-hint`} className="mt-1 text-xs text-muted-foreground">{hint}</p>}
      {error && <p id={`${id}-error`} role="alert" className="mt-1 text-xs text-destructive">{error}</p>}
    </div>
  );
}

function Check({ id, checked, onChange, error, children }: { id: string; checked: boolean; onChange: (v: boolean) => void; error?: string; children: ReactNode }) {
  return (
    <div>
      <label htmlFor={id} className="flex cursor-pointer items-start gap-2.5 text-sm">
        <input id={id} type="checkbox" className="mt-0.5 h-4 w-4 shrink-0 accent-primary" checked={checked} onChange={(e) => onChange(e.target.checked)} aria-invalid={Boolean(error)} />
        <span>{children}</span>
      </label>
      {error && <p role="alert" className="mt-1 text-xs text-destructive">{error}</p>}
    </div>
  );
}

function Honeypot({ value, onChange }: { value: string; onChange: (v: string) => void }) {
  return (
    <div aria-hidden className="absolute -left-[9999px] h-0 w-0 overflow-hidden">
      <label htmlFor="website">No llenes este campo</label>
      <input id="website" name="website" tabIndex={-1} autoComplete="off" value={value} onChange={(e) => onChange(e.target.value)} />
    </div>
  );
}

function PersonFields({ prefix, form, set, errors }: { prefix: string; form: Record<string, string>; set: (key: string, value: string) => void; errors: Errors }) {
  return (
    <div className="grid gap-4 sm:grid-cols-2">
      <Field id={`${prefix}-name`} label="Nombre completo" error={errors.filer_name}>
        <input id={`${prefix}-name`} className={inputCls} value={form.filer_name} onChange={(e) => set("filer_name", e.target.value)} autoComplete="name" required />
      </Field>
      <Field id={`${prefix}-capacity`} label="Actúas como" error={errors.filer_capacity}>
        <select id={`${prefix}-capacity`} className={inputCls} value={form.filer_capacity} onChange={(e) => set("filer_capacity", e.target.value)}>
          <option value="holder">Titular de los derechos</option>
          <option value="representative">Representante del titular</option>
        </select>
      </Field>
      {form.filer_capacity === "representative" && (
        <Field id={`${prefix}-represented`} label="Nombre o razón social del titular que representas" error={errors.represented_name}>
          <input id={`${prefix}-represented`} className={inputCls} value={form.represented_name} onChange={(e) => set("represented_name", e.target.value)} />
        </Field>
      )}
      <Field id={`${prefix}-email`} label="Correo electrónico" error={errors.email}>
        <input id={`${prefix}-email`} type="email" className={inputCls} value={form.email} onChange={(e) => set("email", e.target.value)} autoComplete="email" required />
      </Field>
      <Field id={`${prefix}-alt`} label="Correo alterno (opcional)" error={errors.alt_email}>
        <input id={`${prefix}-alt`} type="email" className={inputCls} value={form.alt_email} onChange={(e) => set("alt_email", e.target.value)} />
      </Field>
      <Field id={`${prefix}-phone`} label="Teléfono (opcional)" error={errors.phone}>
        <input id={`${prefix}-phone`} type="tel" className={inputCls} value={form.phone} onChange={(e) => set("phone", e.target.value)} autoComplete="tel" />
      </Field>
      <Field id={`${prefix}-address`} label="Domicilio" error={errors.address} hint="Lo pide la ley para el aviso.">
        <input id={`${prefix}-address`} className={inputCls} value={form.address} onChange={(e) => set("address", e.target.value)} autoComplete="street-address" required />
      </Field>
    </div>
  );
}

const PERSON = { filer_name: "", filer_capacity: "holder", represented_name: "", email: "", alt_email: "", phone: "", address: "" };

export function CopyrightForms() {
  const params = useSearchParams();
  const counterRef = params.get("contra") ?? "";
  const [tab, setTab] = useState<"notice" | "counter">(counterRef ? "counter" : "notice");

  return (
    <div className="mt-8">
      <div role="tablist" aria-label="Tipo de formulario" className="inline-flex rounded-lg border border-border/60 bg-card p-1">
        <button role="tab" aria-selected={tab === "notice"} onClick={() => setTab("notice")} className={`rounded-md px-3 py-1.5 text-sm ${tab === "notice" ? "bg-primary text-primary-foreground" : "text-muted-foreground"}`}>
          Enviar aviso
        </button>
        <button role="tab" aria-selected={tab === "counter"} onClick={() => setTab("counter")} className={`rounded-md px-3 py-1.5 text-sm ${tab === "counter" ? "bg-primary text-primary-foreground" : "text-muted-foreground"}`}>
          Enviar contra-aviso
        </button>
      </div>
      <div role="tabpanel" className="mt-6">
        {tab === "notice" ? <NoticeForm /> : <CounterForm initialReference={counterRef} />}
      </div>
    </div>
  );
}

function NoticeForm() {
  const [form, setForm] = useState({ ...PERSON, content_url: "", work_description: "", facts: "" });
  const [sworn, setSworn] = useState(false);
  const [penalty, setPenalty] = useState(false);
  const [website, setWebsite] = useState("");
  const [errors, setErrors] = useState<Errors>({});
  const [message, setMessage] = useState<string | null>(null);
  const [reference, setReference] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const set = (key: string, value: string) => setForm((current) => ({ ...current, [key]: value }));

  const submit = async (event: FormEvent) => {
    event.preventDefault();
    setBusy(true);
    setErrors({});
    setMessage(null);
    try {
      const { data } = await apiClient.post<{ data: { reference: string } }>("/copyright-notices", {
        ...form,
        sworn_statement: sworn,
        penalty_acknowledged: penalty,
        website,
      });
      setReference(data.data.reference);
    } catch (e) {
      const parsed = readErrors(e);
      setErrors(parsed.errors);
      setMessage(parsed.message);
    } finally {
      setBusy(false);
    }
  };

  if (reference) {
    return (
      <p role="status" className="flex items-start gap-2 rounded-xl border border-emerald-500/40 bg-emerald-500/10 p-4 text-sm text-emerald-700 dark:text-emerald-300">
        <CheckCircle2 className="mt-0.5 h-4 w-4 shrink-0" aria-hidden />
        Recibimos tu aviso. Tu referencia es <strong className="font-mono">{reference}</strong>. Te enviamos una confirmación por correo.
      </p>
    );
  }

  return (
    <form onSubmit={submit} className="relative space-y-5" noValidate>
      <Honeypot value={website} onChange={setWebsite} />
      <Field id="notice-url" label="Dirección exacta del contenido en CharBook" error={errors.content_url} hint="Por ejemplo, la página de la obra o del capítulo.">
        <input id="notice-url" type="url" className={inputCls} value={form.content_url} onChange={(e) => set("content_url", e.target.value)} placeholder="https://…/libro/…" required />
      </Field>
      <Field id="notice-work" label="Tu obra protegida" error={errors.work_description} hint="Título, autor y dónde se publicó.">
        <textarea id="notice-work" className={areaCls} value={form.work_description} onChange={(e) => set("work_description", e.target.value)} required />
      </Field>
      <Field id="notice-facts" label="Qué infringe tus derechos" error={errors.facts} hint="Explica brevemente qué parte se copió o se usa sin permiso.">
        <textarea id="notice-facts" className={areaCls} value={form.facts} onChange={(e) => set("facts", e.target.value)} required />
      </Field>
      <PersonFields prefix="notice" form={form} set={set} errors={errors} />
      <div className="space-y-3 rounded-lg border border-border/60 p-4">
        <Check id="notice-sworn" checked={sworn} onChange={setSworn} error={errors.sworn_statement}>
          Declaro bajo protesta de decir verdad que la información es cierta, que creo de buena fe que el uso no está autorizado y que soy titular de los derechos o estoy autorizado para actuar en su nombre.
        </Check>
        <Check id="notice-penalty" checked={penalty} onChange={setPenalty} error={errors.penalty_acknowledged}>
          Sé que presentar un aviso con información falsa puede sancionarse conforme al artículo 232 Quinquies de la Ley Federal del Derecho de Autor.
        </Check>
      </div>
      {message && <p role="alert" className="text-sm text-destructive">{message}</p>}
      <Button type="submit" disabled={busy}>
        {busy && <Loader2 className="mr-2 h-4 w-4 animate-spin" />} Enviar aviso
      </Button>
    </form>
  );
}

function CounterForm({ initialReference }: { initialReference: string }) {
  const [reference, setReference] = useState(initialReference);
  const [form, setForm] = useState({ ...PERSON, basis: "ownership", justification: "", evidence_url: "" });
  const [sworn, setSworn] = useState(false);
  const [penalty, setPenalty] = useState(false);
  const [website, setWebsite] = useState("");
  const [errors, setErrors] = useState<Errors>({});
  const [message, setMessage] = useState<string | null>(null);
  const [done, setDone] = useState(false);
  const [busy, setBusy] = useState(false);
  const set = (key: string, value: string) => setForm((current) => ({ ...current, [key]: value }));

  const submit = async (event: FormEvent) => {
    event.preventDefault();
    if (!/^[A-Za-z0-9-]{4,24}$/.test(reference.trim())) {
      setErrors({ reference: "Escribe la referencia que te enviamos por correo (por ejemplo, DA-ABC123XYZ0)." });
      return;
    }
    setBusy(true);
    setErrors({});
    setMessage(null);
    try {
      await apiClient.post(`/copyright-notices/${encodeURIComponent(reference.trim())}/counter`, {
        ...form,
        evidence_url: form.evidence_url || undefined,
        sworn_statement: sworn,
        penalty_acknowledged: penalty,
        website,
      });
      setDone(true);
    } catch (e) {
      const parsed = readErrors(e);
      setErrors(parsed.errors);
      setMessage(parsed.message);
    } finally {
      setBusy(false);
    }
  };

  if (done) {
    return (
      <p role="status" className="flex items-start gap-2 rounded-xl border border-emerald-500/40 bg-emerald-500/10 p-4 text-sm text-emerald-700 dark:text-emerald-300">
        <CheckCircle2 className="mt-0.5 h-4 w-4 shrink-0" aria-hidden />
        Recibimos tu contra-aviso y enviamos una copia a quien presentó el aviso. Te escribiremos con la decisión.
      </p>
    );
  }

  return (
    <form onSubmit={submit} className="relative space-y-5" noValidate>
      <Honeypot value={website} onChange={setWebsite} />
      <Field id="counter-ref" label="Referencia del aviso" error={errors.reference} hint="Viene en el correo en el que te avisamos que retiramos tu contenido.">
        <input id="counter-ref" className={`${inputCls} font-mono uppercase`} value={reference} onChange={(e) => setReference(e.target.value)} required />
      </Field>
      <PersonFields prefix="counter" form={form} set={set} errors={errors} />
      <Field id="counter-basis" label="Por qué puedes publicar ese contenido" error={errors.basis}>
        <select id="counter-basis" className={inputCls} value={form.basis} onChange={(e) => set("basis", e.target.value)}>
          <option value="ownership">Soy titular de los derechos</option>
          <option value="license">Tengo licencia o autorización por escrito</option>
          <option value="exception">El uso está permitido por una excepción de la ley</option>
          <option value="public_domain">La obra es de dominio público</option>
        </select>
      </Field>
      <Field id="counter-justification" label="Explicación y pruebas" error={errors.justification} hint="Describe el contrato, licencia o la razón legal. Puedes agregar un enlace a tus pruebas.">
        <textarea id="counter-justification" className={areaCls} value={form.justification} onChange={(e) => set("justification", e.target.value)} required />
      </Field>
      <Field id="counter-evidence" label="Enlace a tus pruebas (opcional)" error={errors.evidence_url}>
        <input id="counter-evidence" type="url" className={inputCls} value={form.evidence_url} onChange={(e) => set("evidence_url", e.target.value)} />
      </Field>
      <div className="space-y-3 rounded-lg border border-border/60 p-4">
        <Check id="counter-sworn" checked={sworn} onChange={setSworn} error={errors.sworn_statement}>
          Declaro bajo protesta de decir verdad que la información es cierta.
        </Check>
        <Check id="counter-penalty" checked={penalty} onChange={setPenalty} error={errors.penalty_acknowledged}>
          Sé que presentar un contra-aviso con información falsa puede sancionarse conforme al artículo 232 Quinquies de la Ley Federal del Derecho de Autor.
        </Check>
      </div>
      {message && <p role="alert" className="text-sm text-destructive">{message}</p>}
      <Button type="submit" disabled={busy}>
        {busy && <Loader2 className="mr-2 h-4 w-4 animate-spin" />} Enviar contra-aviso
      </Button>
    </form>
  );
}
