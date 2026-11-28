import type { Metadata } from "next";
import { LegalVersionDocument, legalVersionsMetadata } from "@/components/legal/legal-routes";

export const revalidate = 3600;

export async function generateMetadata({ params }: { params: Promise<{ version: string }> }): Promise<Metadata> {
  const { version } = await params;
  const base = legalVersionsMetadata("cookies");
  return { ...base, title: `${String(base.title)} · ${version}` };
}

export default async function Page({ params }: { params: Promise<{ version: string }> }) {
  const { version } = await params;
  return <LegalVersionDocument type="cookies" version={version} />;
}
