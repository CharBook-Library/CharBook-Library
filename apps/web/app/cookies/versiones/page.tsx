import { LegalVersionsList, legalVersionsMetadata } from "@/components/legal/legal-routes";

export const revalidate = 300;
export const metadata = legalVersionsMetadata("cookies");

export default function Page() {
  return <LegalVersionsList type="cookies" />;
}
