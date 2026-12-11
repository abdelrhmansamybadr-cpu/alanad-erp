import { useState } from "react";
import { Link } from "react-router";
import { CheckCircle2, ChevronLeft, ChevronRight, ArrowLeft, ArrowRight, Compass, ListTodo, Route } from "lucide-react";
import { Card, CardContent, CardHeader, CardTitle } from "../ui/card";
import { Button } from "../ui/button";
import { useI18n } from "../../context/I18nContext";
import { useAuth } from "../../context/AuthContext";
import { useAccess } from "../../access";
import { useApi } from "../../hooks/useApi";
import { roleGuide } from "./roleGuide";

interface Task { key: string; step: string; count: number; title_en: string; title_ar: string; do_en: string; do_ar: string; page: string }
interface Work { tasks: Task[]; total: number; cycle?: { step: string; waiting: number }[] }

/** the order cycle as the owner drew it: name, who works there, the page that shows it */
const STEPS: Record<string, { en: string; ar: string; who_en: string; who_ar: string; page: string }> = {
  orders: { en: "Orders by e-mail", ar: "الطلبيات بالبريد", who_en: "order reviewer", who_ar: "مراجع الطلبيات", page: "/sales/inbound" },
  store: { en: "Store", ar: "المخزن", who_en: "store head", who_ar: "رئيس المخزن", page: "/sales/inbound" },
  finance: { en: "Finance", ar: "المالية", who_en: "accountant", who_ar: "المحاسب", page: "/procurement/sourcing" },
  purchasing: { en: "Purchasing", ar: "المشتريات", who_en: "purchasing & buyers", who_ar: "المشتريات والمندوبون", page: "/procurement/sourcing" },
  gate: { en: "Gate", ar: "البوابة", who_en: "gate, counter, quality", who_ar: "البوابة والعدّاد والجودة", page: "/inventory/receiving" },
  preparation: { en: "Preparation & grades", ar: "التجهيز والفرز", who_en: "head of preparation", who_ar: "رئيس التجهيز", page: "/production/queue" },
  packing: { en: "Packing", ar: "التعبئة", who_en: "packers", who_ar: "التعبئة", page: "/production/packing" },
  trucks: { en: "Trucks to clients", ar: "الشاحنات للعملاء", who_en: "dispatch & gate", who_ar: "الشحن والبوابة", page: "/sales/shipments" },
};

/** Home page, top: who I am in the system, what is waiting for me now, and (for managers) where every order stands. */
export function MyWork() {
  const { isRTL } = useI18n();
  const { me } = useAuth();
  const { canOpen } = useAccess();
  const work = useApi<Work>("/my/work");
  const guide = roleGuide(me?.role);
  const [all, setAll] = useState(false);
  const [showSteps, setShowSteps] = useState(() => localStorage.getItem("role-steps-hidden") !== "1");
  const Go = isRTL ? ChevronLeft : ChevronRight;
  const Arrow = isRTL ? ArrowLeft : ArrowRight;
  const tasks = (work.data?.tasks ?? []).filter((t) => canOpen(t.page));
  const flip = () => { localStorage.setItem("role-steps-hidden", showSteps ? "1" : "0"); setShowSteps(!showSteps); };

  return (
    <div className="space-y-6">
      {/* 1. my role, in plain words */}
      <Card className="border-primary/30 bg-primary/5" data-testid="role-guide">
        <CardContent className="pt-5 pb-4">
          <div className="flex items-start gap-3">
            <Compass className="h-6 w-6 text-primary shrink-0 mt-0.5" />
            <div className="flex-1 min-w-0">
              <p className="text-xs font-semibold text-primary mb-1">{isRTL ? "دورك في النظام" : "Your job in the system"}</p>
              <p className="font-medium leading-relaxed">{isRTL ? guide.ar : guide.en}</p>
              {showSteps && (
                <ol className="mt-3 space-y-1.5 text-sm text-muted-foreground list-decimal ps-5">
                  {(isRTL ? guide.steps_ar : guide.steps_en).map((s) => <li key={s}>{s}</li>)}
                </ol>
              )}
              <Link to="/start" className="mt-3 inline-flex items-center gap-1 rounded-md bg-primary px-3 py-1.5 text-xs font-semibold text-primary-foreground hover:opacity-90">
                {isRTL ? "جديد هنا؟ شاهد رحلة الطلبية في 5 دقائق" : "New here? See the journey of an order in 5 minutes"}<Go className="h-3.5 w-3.5" />
              </Link>
              <br />
              <button type="button" onClick={flip} className="mt-2 text-xs text-primary hover:underline">
                {showSteps ? (isRTL ? "إخفاء الخطوات" : "Hide the steps") : (isRTL ? "كيف أعمل؟ اعرض الخطوات" : "How do I work? Show the steps")}
              </button>
            </div>
          </div>
        </CardContent>
      </Card>

      {/* 2. the order cycle, for managers */}
      {work.data?.cycle && (
        <Card data-testid="cycle-map">
          <CardHeader className="pb-2">
            <CardTitle className="text-lg flex items-center gap-2"><Route className="h-5 w-5 text-primary" />{isRTL ? "أين وصلت الطلبيات؟" : "Where are the orders?"}</CardTitle>
            <p className="text-sm text-muted-foreground">
              {isRTL ? "رحلة الطلبية من البريد إلى الشاحنة. الرقم = عدد الأعمال التي تنتظر في هذه الخطوة الآن. اضغط على أي خطوة لفتحها."
                : "The journey of an order from the e-mail to the truck. The number = work waiting at that step now. Press a step to open it."}
            </p>
          </CardHeader>
          <CardContent>
            <div className="flex flex-wrap items-stretch gap-2">
              {work.data.cycle.map((c, i) => {
                const s = STEPS[c.step];
                if (!s) return null;
                const busy = c.waiting > 0;
                return (
                  <div key={c.step} className="flex items-center gap-2">
                    <Link to={s.page} className={`block w-36 rounded-lg border px-3 py-2 transition-shadow hover:shadow-md ${busy ? "border-amber-400 bg-amber-50 dark:bg-amber-950/30" : "border-emerald-300 bg-emerald-50/60 dark:bg-emerald-950/20"}`}>
                      <span className="block text-[11px] text-muted-foreground">{i + 1}</span>
                      <span className="block font-semibold text-sm">{isRTL ? s.ar : s.en}</span>
                      <span className="block text-[11px] text-muted-foreground truncate">{isRTL ? s.who_ar : s.who_en}</span>
                      <span className={`mt-1 block text-xl font-bold ${busy ? "text-amber-700 dark:text-amber-300" : "text-emerald-700 dark:text-emerald-300"}`} dir="ltr">{c.waiting}</span>
                    </Link>
                    {i < work.data!.cycle!.length - 1 && <Arrow className="h-4 w-4 text-muted-foreground shrink-0" />}
                  </div>
                );
              })}
            </div>
          </CardContent>
        </Card>
      )}
      {/* 3. what is waiting for me */}
      <Card data-testid="my-work">
        <CardHeader className="pb-2">
          <CardTitle className="text-lg flex items-center gap-2">
            <ListTodo className="h-5 w-5 text-primary" />
            {isRTL ? "المطلوب مني الآن" : "What I need to do now"}
            {tasks.length > 0 && <span className="ms-1 inline-flex h-6 min-w-6 items-center justify-center rounded-full bg-amber-500 px-2 text-xs font-bold text-white">{tasks.reduce((s, t) => s + t.count, 0)}</span>}
          </CardTitle>
        </CardHeader>
        <CardContent>
          {work.loading && !work.data ? (
            <p className="text-sm text-muted-foreground">{isRTL ? "جارٍ التحميل…" : "Loading…"}</p>
          ) : work.error ? (
            <p className="text-sm text-destructive">{work.error}</p>
          ) : tasks.length === 0 ? (
            <div className="flex items-center gap-3 rounded-lg bg-emerald-50 dark:bg-emerald-950/30 px-4 py-3 text-emerald-800 dark:text-emerald-200">
              <CheckCircle2 className="h-6 w-6 shrink-0" />
              <p className="text-sm">{isRTL ? "لا يوجد شيء ينتظرك الآن. عندما يصل عمل جديد لك سيظهر هنا." : "Nothing is waiting for you now. New work for you will appear here."}</p>
            </div>
          ) : (
            <ul className="divide-y">
              {(all ? tasks : tasks.slice(0, 6)).map((t) => (
                <li key={t.key} className="py-3 first:pt-0 last:pb-0">
                  <Link to={t.page} className="group flex items-start gap-3">
                    <span className="mt-0.5 inline-flex h-8 min-w-8 items-center justify-center rounded-full bg-amber-100 px-2 text-sm font-bold text-amber-800 dark:bg-amber-900/50 dark:text-amber-200" dir="ltr">{t.count}</span>
                    <span className="flex-1 min-w-0">
                      <span className="block font-semibold group-hover:text-primary">{isRTL ? t.title_ar : t.title_en}</span>
                      <span className="block text-sm text-muted-foreground leading-relaxed">{isRTL ? t.do_ar : t.do_en}</span>
                    </span>
                    <Button size="sm" variant="outline" className="shrink-0 gap-1" tabIndex={-1}>{isRTL ? "افتح" : "Open"}<Go className="h-4 w-4" /></Button>
                  </Link>
                </li>
              ))}
            </ul>
          )}
          {tasks.length > 6 && (
            <button type="button" onClick={() => setAll(!all)} className="mt-3 text-sm font-medium text-primary hover:underline">
              {all ? (isRTL ? "عرض أقل" : "Show less") : (isRTL ? `عرض الكل (${tasks.length})` : `Show all (${tasks.length})`)}
            </button>
          )}
        </CardContent>
      </Card>

    </div>
  );
}
