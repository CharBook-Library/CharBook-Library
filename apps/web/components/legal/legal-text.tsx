import type { ReactNode } from "react";
import Link from "next/link";

const TOKEN = /(\*\*[^*]+\*\*|\[[^\]]+\]\([^)\s]+\))/g;

function renderLink(label: string, href: string, key: string): ReactNode {
  const className = "font-medium text-primary underline-offset-2 hover:underline";
  if (href.startsWith("/") && !href.startsWith("//")) {
    return <Link key={key} href={href} className={className}>{label}</Link>;
  }
  if (href.startsWith("mailto:")) {
    return <a key={key} href={href} className={className}>{label}</a>;
  }
  if (href.startsWith("https://")) {
    return <a key={key} href={href} className={className} target="_blank" rel="noopener noreferrer">{label}</a>;
  }
  return <span key={key}>{label}</span>;
}

export function LegalText({ text }: { text: string }) {
  const parts = text.split(TOKEN).filter((part) => part !== "");

  return (
    <>
      {parts.map((part, index) => {
        const key = `${index}-${part.slice(0, 12)}`;
        if (part.startsWith("**") && part.endsWith("**")) {
          return <strong key={key} className="font-semibold text-foreground">{part.slice(2, -2)}</strong>;
        }
        const link = part.match(/^\[([^\]]+)\]\(([^)\s]+)\)$/);
        if (link) return renderLink(link[1], link[2], key);
        return <span key={key}>{part}</span>;
      })}
    </>
  );
}
