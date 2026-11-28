import { CurrentLegalDocument, legalMetadata } from "@/components/legal/legal-routes";

export const revalidate = 300;
export const metadata = legalMetadata("cookies");

export default function Page() {
  return <CurrentLegalDocument type="cookies" />;
}
