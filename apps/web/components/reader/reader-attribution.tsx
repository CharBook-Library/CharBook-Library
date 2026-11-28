import { BookOpen } from "lucide-react";
import { cn } from "@/lib/utils";

export function ReaderAttribution({ className }: { className?: string }) {
  return (
    <div className={cn("mt-14 flex select-none flex-col items-center gap-3 text-center", className)}>
      <div aria-hidden className="flex items-center gap-2 opacity-25">
        <span className="h-px w-10 bg-current" />
        <span className="h-1 w-1 rotate-45 bg-current" />
        <span className="h-px w-10 bg-current" />
      </div>
      <p className="flex items-center gap-2">
        <span
          aria-hidden
          className="flex h-[18px] w-[18px] items-center justify-center rounded-[5px] bg-gradient-to-br from-primary to-amber-400 shadow-sm"
        >
          <BookOpen className="h-[11px] w-[11px] text-primary-foreground" strokeWidth={2.5} />
        </span>
        <span className="text-[10px] uppercase tracking-[0.2em] opacity-55">Publicado en</span>
        <span className="font-serif text-xs font-semibold tracking-tight opacity-75" translate="no">
          CharBook Library
        </span>
      </p>
    </div>
  );
}
