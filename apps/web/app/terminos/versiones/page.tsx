import { LegalVersionsList, legalVersionsMetadata } from "@/components/legal/legal-routes";

export const revalidate = 300;
export const metadata = legalVersionsMetadata("terms");

export default function Page() {
  return <LegalVersionsList type="terms" />;
}
