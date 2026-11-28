import type { Metadata } from "next";
import Link from "next/link";

export const metadata: Metadata = {
  title: "Eliminar cuenta",
  description: "Cómo solicitar la eliminación de tu cuenta de CharBook Library.",
};

const CONTACT_EMAIL = "charbooklibrary@gmail.com";

export default function DeleteAccountPage() {
  return (
    <div className="mx-auto max-w-2xl px-4 py-10 md:py-14">
      <h1 className="font-serif text-3xl font-bold tracking-tight md:text-4xl">
        Eliminar cuenta
      </h1>
      <p className="mt-3 text-sm leading-relaxed text-muted-foreground">
        Puedes solicitar que eliminemos tu cuenta de CharBook Library desde la web o por correo.
      </p>

      <section className="mt-8 rounded-xl border border-border/60 bg-card p-5">
        <h2 className="text-base font-semibold">Desde tu cuenta</h2>
        <ol className="mt-3 list-decimal space-y-2 pl-5 text-sm leading-relaxed text-muted-foreground">
          <li>
            <Link href="/login" className="font-medium text-foreground underline underline-offset-4">
              Inicia sesión
            </Link>{" "}
            en CharBook Library.
          </li>
          <li>
            Abre <Link href="/ajustes/seguridad" className="font-medium text-foreground underline underline-offset-4">Ajustes → Seguridad</Link>.
          </li>
          <li>
            En “Eliminar mi cuenta”, confirma la solicitud. Por seguridad, puede que debas confirmar tu contraseña.
          </li>
        </ol>
      </section>

      <section className="mt-4 rounded-xl border border-border/60 bg-card p-5">
        <h2 className="text-base font-semibold">Si no puedes iniciar sesión</h2>
        <p className="mt-2 text-sm leading-relaxed text-muted-foreground">
          Escríbenos desde el correo asociado a tu cuenta y solicita su eliminación. Te ayudaremos a verificar que eres
          la persona titular antes de procesarla.
        </p>
        <a
          href={`mailto:${CONTACT_EMAIL}?subject=Solicitud%20de%20eliminaci%C3%B3n%20de%20cuenta`}
          className="mt-3 inline-flex font-medium text-foreground underline underline-offset-4"
        >
          {CONTACT_EMAIL}
        </a>
      </section>

      <p className="mt-6 text-xs leading-relaxed text-muted-foreground">
        La eliminación puede requerir atención asistida si la cuenta tiene compras, saldo, suscripciones o ganancias por
        resolver. Consulta también nuestro <Link href="/privacidad" className="underline underline-offset-4">Aviso de Privacidad</Link>.
      </p>
    </div>
  );
}
