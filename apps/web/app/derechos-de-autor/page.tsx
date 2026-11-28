import { Suspense } from "react";
import Link from "next/link";
import { Copyright } from "lucide-react";
import { CopyrightForms } from "./copyright-forms";

export const metadata = {
  title: "Derechos de autor",
  description: "Cómo reportar en CharBook Library un contenido que infringe tus derechos de autor y cómo responder si retiramos tu obra.",
  alternates: { canonical: "/derechos-de-autor" },
};

export default function DerechosDeAutorPage() {
  return (
    <div className="mx-auto max-w-3xl px-4 py-10 md:py-14">
      <span className="inline-flex h-12 w-12 items-center justify-center rounded-xl border border-primary/25 bg-primary/[0.07]">
        <Copyright className="h-6 w-6 text-primary" strokeWidth={1.75} aria-hidden />
      </span>
      <h1 className="mt-5 font-serif text-3xl font-bold tracking-tight md:text-4xl">Derechos de autor</h1>
      <div className="mt-4 space-y-3 text-sm leading-relaxed text-muted-foreground">
        <p>
          Si una obra, imagen o comentario en CharBook usa sin permiso algo protegido por tus derechos de autor, envíanos un
          aviso. No pedimos certificados de registro. Lo revisamos con rapidez y, si cumple los requisitos de la ley,
          retiramos o bloqueamos el contenido y avisamos a quien lo publicó.
        </p>
        <p>
          Si retiramos tu contenido y crees que fue un error, envía un contra-aviso con la referencia que te mandamos.
          Enviamos una copia a quien presentó el aviso; si en 15 días hábiles no demuestra haber iniciado un procedimiento
          legal, podemos restablecer el contenido. Cerramos las cuentas que infringen derechos de forma reiterada.
        </p>
        <p>
          Más detalles en los <Link href="/terminos#derechos-de-autor" className="font-medium text-primary hover:underline">Términos y Condiciones</Link>.
          Usamos tus datos solo para atender el aviso, como explica el <Link href="/privacidad" className="font-medium text-primary hover:underline">Aviso de Privacidad</Link>.
        </p>
      </div>
      <Suspense fallback={null}>
        <CopyrightForms />
      </Suspense>
    </div>
  );
}
