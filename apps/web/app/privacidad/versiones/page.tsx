import { LegalVersionsList, legalVersionsMetadata } from "@/components/legal/legal-routes";

export const revalidate = 300;
export const metadata = legalVersionsMetadata("privacy");

export default function Page() {
  return <LegalVersionsList type="privacy" />;
}
