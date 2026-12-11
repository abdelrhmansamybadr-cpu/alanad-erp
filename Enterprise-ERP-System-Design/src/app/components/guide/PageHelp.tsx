import { useState } from "react";
import { useLocation } from "react-router";
import { Info, HelpCircle, X } from "lucide-react";
import { useI18n } from "../../context/I18nContext";
import { pageGuide } from "./pageGuide";

const KEY = "page-help-hidden";
const hiddenSet = (): Set<string> => { try { return new Set(JSON.parse(localStorage.getItem(KEY) ?? "[]")); } catch { return new Set(); } };

/** The one-sentence explanation at the top of every page. "Got it" folds it into a small "What is this page?" link. */
export function PageHelp() {
  const { isRTL } = useI18n();
  const { pathname } = useLocation();
  const text = pathname === "/" ? null : pageGuide(pathname);
  const page = "/" + pathname.split("/").filter(Boolean).filter((s) => !/^\d+$/.test(s)).join("/");   // detail pages share their list's switch
  const [hidden, setHidden] = useState(hiddenSet);
  if (!text) return null;
  const toggle = (hide: boolean) => {
    const s = new Set(hidden);
    if (hide) s.add(page); else s.delete(page);
    localStorage.setItem(KEY, JSON.stringify([...s]));
    setHidden(s);
  };
  if (hidden.has(page)) {
    return (
      <button type="button" onClick={() => toggle(false)} className="mb-3 inline-flex items-center gap-1 text-xs text-muted-foreground hover:text-primary" data-testid="page-help-open">
        <HelpCircle className="h-3.5 w-3.5" />{isRTL ? "ما هذه الصفحة؟" : "What is this page?"}
      </button>
    );
  }
  return (
    <div className="mb-4 flex items-start gap-3 rounded-lg border border-sky-200 bg-sky-50 px-4 py-3 text-sm text-sky-950 dark:border-sky-900 dark:bg-sky-950/40 dark:text-sky-100" data-testid="page-help">
      <Info className="h-5 w-5 shrink-0 text-sky-600 mt-0.5" />
      <p className="flex-1 leading-relaxed">{isRTL ? text[1] : text[0]}</p>
      <button type="button" onClick={() => toggle(true)} className="shrink-0 inline-flex items-center gap-1 rounded px-2 py-0.5 text-xs font-medium text-sky-700 hover:bg-sky-100 dark:text-sky-300 dark:hover:bg-sky-900" aria-label={isRTL ? "فهمت" : "Got it"}>
        <X className="h-3.5 w-3.5" />{isRTL ? "فهمت" : "Got it"}
      </button>
    </div>
  );
}
