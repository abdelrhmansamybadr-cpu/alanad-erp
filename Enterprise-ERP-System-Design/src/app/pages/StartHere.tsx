import { useState } from "react";
import { Link } from "react-router";
import {
  Mail, Warehouse, Landmark, ShoppingBasket, DoorOpen, Scissors, Package, Truck, UserRound, MousePointerClick,
  ArrowLeft, ArrowRight, ChevronLeft, ChevronRight, TriangleAlert, BookOpen, Sparkles, CircleCheck,
} from "lucide-react";
import { useI18n } from "../context/I18nContext";
import { useAccess } from "../access";

/**
 * "Start here": the story of ONE client order, from the e-mail to the truck, told as the stations of a road.
 * Every station: what happens, who does it, the button they press, the page to open, and what to do when it goes wrong.
 * Pure explanation, no data: it must make sense to a new employee on day one.
 */
interface Station {
  icon: React.ComponentType<{ className?: string }>;
  en: string; ar: string;
  who_en: string; who_ar: string;
  what_en: string; what_ar: string;
  press_en: string[]; press_ar: string[];
  page: string;
  wrong_en?: string; wrong_ar?: string;
}

const ROAD: Station[] = [
  { icon: Mail, en: "The order arrives", ar: "وصول الطلبية", who_en: "Order reviewer", who_ar: "مراجع الطلبيات",
    what_en: "A client sends its order by e-mail (a PDF). The system reads it by itself and writes the lines: product, quantity, delivery date. The reviewer only checks it.",
    what_ar: "يرسل العميل طلبيته بالبريد (ملف PDF). النظام يقرؤها وحده ويكتب البنود: المنتج والكمية وتاريخ التسليم. المراجع يتأكد فقط.",
    press_en: ["Open the order", "Correct any wrong line", "Confirm"], press_ar: ["افتح الطلبية", "صحّح أي بند خطأ", "تأكيد"],
    page: "/sales/inbound", wrong_en: "Wrong or fake order? Press Reject and write why.", wrong_ar: "طلبية خطأ أو غير صحيحة؟ اضغط \"رفض\" واكتب السبب." },
  { icon: Warehouse, en: "The store checks", ar: "المخزن يفحص", who_en: "Store head", who_ar: "رئيس المخزن",
    what_en: "The confirmed order goes to the store. The system shows what is already in the cold rooms. If everything is there, it goes straight to preparation. If something is short, the store asks Purchasing for it.",
    what_ar: "الطلبية المؤكدة تذهب للمخزن، والنظام يعرض الموجود في غرف التبريد. إذا كان كل شيء موجوداً تذهب مباشرة للتجهيز. وإذا نقص شيء يطلبه المخزن من المشتريات.",
    press_en: ["Open the order", "Send to Purchasing (only if short)"], press_ar: ["افتح الطلبية", "إرسال للمشتريات (عند النقص فقط)"],
    page: "/sales/inbound" },
  { icon: Landmark, en: "Finance approves", ar: "المالية تعتمد", who_en: "Accountant (Finance)", who_ar: "المحاسب (المالية)",
    what_en: "Before anyone spends money, Finance approves the purchase list and chooses how the seller is paid: now, end of month, or other. If paid now, Finance uploads the photo of the transfer.",
    what_ar: "قبل صرف أي مبلغ، تعتمد المالية قائمة الشراء وتختار طريقة الدفع للبائع: فوراً، أو آخر الشهر، أو غير ذلك. إذا كان الدفع فوراً ترفع المالية صورة التحويل.",
    press_en: ["Approve", "Upload the transfer photo"], press_ar: ["اعتماد", "رفع صورة التحويل"],
    page: "/procurement/sourcing", wrong_en: "Finance can STOP any order at any time (for example the client has not paid) and send it back to the step it chooses.", wrong_ar: "تستطيع المالية إيقاف أي طلبية في أي وقت (مثلاً العميل لم يدفع) وإرجاعها للخطوة التي تختارها." },
  { icon: ShoppingBasket, en: "Buying in the market", ar: "الشراء من السوق", who_en: "Purchasing head and buyers", who_ar: "مدير المشتريات والمندوبون",
    what_en: "The purchasing head gives each item to a buyer. The buyer goes to the market, buys, and records the seller, the weight and the price. The system compares the price with the week's agreed price.",
    what_ar: "مدير المشتريات يعطي كل صنف لمندوب. المندوب يذهب للسوق ويشتري، ثم يسجل البائع والوزن والسعر. والنظام يقارن السعر بسعر الأسبوع المتفق عليه.",
    press_en: ["Choose a buyer (head)", "Record what I bought (buyer)"], press_ar: ["اختيار المندوب (المدير)", "تسجيل ما اشتريته (المندوب)"],
    page: "/procurement/sourcing" },
  { icon: DoorOpen, en: "The truck at the gate", ar: "الشاحنة عند البوابة", who_en: "Gate, counter, Finance, store and quality", who_ar: "البوابة والعدّاد والمالية والمخزن والجودة",
    what_en: "The seller's truck arrives. It is weighed, its temperature taken, the boxes counted, the papers checked, and the quality looked at. Good goods go into the store.",
    what_ar: "تصل شاحنة البائع: توزن، وتُقاس حرارتها، وتُعدّ صناديقها، وتُراجع أوراقها، وتُفحص جودتها. البضاعة الجيدة تدخل المخزن.",
    press_en: ["Weigh and temperature", "Count", "Quality: good / bad", "Into the store"], press_ar: ["الوزن والحرارة", "العدّ", "الجودة: جيدة / سيئة", "إدخال للمخزن"],
    page: "/inventory/receiving", wrong_en: "Bad quality? The buyer chooses the deal with the seller: return everything, return within a day, or keep the good part and return the bad.", wrong_ar: "الجودة سيئة؟ المندوب يختار الاتفاق مع البائع: إرجاع الكل، أو إرجاع خلال يوم، أو أخذ الجيد وإرجاع السيئ." },
  { icon: Scissors, en: "Preparation and grades", ar: "التجهيز والفرز", who_en: "Head of preparation", who_ar: "رئيس التجهيز",
    what_en: "Preparation takes the goods from the store and sorts them: High (for the order), M (second grade), Low (sold on the spot) and EX (destroyed). Each grade is weighed and goes back to the store.",
    what_ar: "التجهيز يأخذ البضاعة من المخزن ويفرزها: High (للطلبية)، وM (درجة ثانية)، وLow (تُباع مباشرة)، وEX (تُتلف). كل درجة توزن وترجع للمخزن.",
    press_en: ["Start preparation", "Enter the weight of each grade"], press_ar: ["بدء التجهيز", "تسجيل وزن كل درجة"],
    page: "/production/queue", wrong_en: "Too much bad goods in a lot? Preparation rejects it and it goes back to the seller.", wrong_ar: "دفعة فيها سيئ كثير؟ التجهيز يرفضها فترجع للبائع." },
  { icon: Package, en: "Packing", ar: "التعبئة", who_en: "Packers", who_ar: "عمال التعبئة",
    what_en: "The goods are packed exactly as the client's contract says: box type, weight per box, the label. Then they go back to the store.",
    what_ar: "تُعبأ البضاعة كما يقول عقد العميل بالضبط: نوع العبوة، ووزن كل عبوة، والملصق. ثم ترجع للمخزن.",
    press_en: ["Start", "Enter boxes, cartons, pallets"], press_ar: ["بدء", "تسجيل العبوات والكراتين والطبليات"],
    page: "/production/packing" },
  { icon: Truck, en: "The truck to the client", ar: "الشاحنة للعميل", who_en: "Dispatch, Finance and gate", who_ar: "الشحن والمالية والبوابة",
    what_en: "The store is the only way out. The truck is loaded, Finance issues the tax invoice, the gate gives the exit permit, and the goods leave for the client.",
    what_ar: "المخزن هو الطريق الوحيد للخروج. تُحمَّل الشاحنة، وتصدر المالية الفاتورة الضريبية، وتعطي البوابة تصريح الخروج، فتخرج البضاعة للعميل.",
    press_en: ["Load", "Invoice", "Exit permit", "Delivered"], press_ar: ["تحميل", "فاتورة", "تصريح خروج", "تم التسليم"],
    page: "/sales/shipments" },
];

const WORDS: [string, string, string, string][] = [
  ["Grade High / M / Low / EX", "الدرجة High / M / Low / EX", "the quality of the goods: best, second, cheap, to destroy", "جودة البضاعة: الأفضل، الثانية، الرخيصة، للإتلاف"],
  ["Purchase list", "قائمة الشراء", "what the store needs bought for an order", "ما يحتاج المخزن شراءه لطلبية"],
  ["Deal with the seller", "الاتفاق مع البائع", "what happens to bad goods: returned or partly kept", "ماذا يحدث للبضاعة السيئة: ترجع كلها أو نأخذ الجيد"],
  ["Use first", "استخدم أولاً", "the goods closest to expiry", "البضاعة الأقرب لانتهاء الصلاحية"],
  ["Entry permit", "إذن الدخول", "permission for a seller's truck to come in", "سماح لشاحنة البائع بالدخول"],
  ["Exit permit", "تصريح الخروج", "permission for our truck to leave with goods", "سماح لشاحنتنا بالخروج بالبضاعة"],
];

export function StartHere() {
  const { isRTL } = useI18n();
  const { canOpen } = useAccess();
  const [at, setAt] = useState(0);
  const T = (en: string, ar: string) => (isRTL ? ar : en);
  const s = ROAD[at];
  const Next = isRTL ? ArrowLeft : ArrowRight;
  const Prev = isRTL ? ArrowRight : ArrowLeft;
  const Go = isRTL ? ChevronLeft : ChevronRight;
  const open = canOpen(s.page);

  return (
    <div className="space-y-8 pb-10">
      <style>{`
        @keyframes sh-rise { from { opacity: 0; transform: translateY(10px) } to { opacity: 1; transform: none } }
        @keyframes sh-drive { 0%,100% { transform: translateX(0) } 50% { transform: translateX(${isRTL ? "-" : ""}4px) } }
        .sh-rise { animation: sh-rise .45s cubic-bezier(.2,.7,.2,1) both }
        .sh-drive { animation: sh-drive 1.6s ease-in-out infinite }
      `}</style>

      {/* hero */}
      <section className="relative overflow-hidden rounded-2xl bg-[#0f2a3d] text-white px-6 py-8 sm:px-10 sm:py-10 sh-rise">
        <div className="pointer-events-none absolute inset-0 opacity-[0.18]" style={{ backgroundImage: "radial-gradient(circle at 1px 1px, #7dd3c7 1px, transparent 0)", backgroundSize: "22px 22px" }} />
        <div className="pointer-events-none absolute -bottom-24 -end-16 h-72 w-72 rounded-full bg-teal-400/25 blur-3xl" />
        <div className="relative max-w-3xl">
          <p className="inline-flex items-center gap-2 rounded-full bg-white/10 px-3 py-1 text-xs font-medium text-teal-200"><Sparkles className="h-3.5 w-3.5" />{T("Start here · 5 minutes", "ابدأ من هنا · 5 دقائق")}</p>
          <h1 className="mt-4 text-3xl sm:text-4xl font-bold leading-tight">{T("The journey of one order", "رحلة طلبية واحدة")}</h1>
          <p className="mt-3 text-base sm:text-lg text-slate-200 leading-relaxed">
            {T("Everything in this system follows one road: a client orders, we buy what is missing, we receive it at the gate, prepare it, pack it and send it. Walk the 8 stations below and you know the whole factory.",
              "كل شيء في هذا النظام يسير على طريق واحد: العميل يطلب، نشتري الناقص، نستلمه عند البوابة، نجهزه، نعبئه، ونرسله. امشِ مع المحطات الثماني في الأسفل وستفهم المصنع كله.")}
          </p>
        </div>
      </section>

      {/* the road */}
      <section aria-label={T("The stations", "المحطات")} className="sh-rise" style={{ animationDelay: ".08s" }}>
        <div className="relative">
          <div className="absolute top-7 inset-x-6 h-1 rounded-full bg-gradient-to-l from-teal-500/30 via-teal-500/60 to-teal-500/30 hidden md:block" />
          <ol className="relative grid grid-cols-4 md:grid-cols-8 gap-y-4">
            {ROAD.map((x, i) => {
              const done = i < at, here = i === at;
              return (
                <li key={x.en} className="flex flex-col items-center text-center">
                  <button type="button" onClick={() => setAt(i)} aria-current={here ? "step" : undefined}
                    className={`relative z-10 flex h-14 w-14 items-center justify-center rounded-2xl border-2 transition-all duration-300 ${here ? "border-teal-600 bg-teal-600 text-white shadow-lg shadow-teal-600/30 scale-110" : done ? "border-teal-500 bg-teal-50 text-teal-700 dark:bg-teal-950/40" : "border-slate-200 bg-white text-slate-500 hover:border-teal-400 dark:bg-slate-900 dark:border-slate-700"}`}>
                    {here ? <Truck className="h-6 w-6 sh-drive" /> : <x.icon className="h-6 w-6" />}
                    <span className={`absolute -top-2 -end-2 flex h-5 min-w-5 items-center justify-center rounded-full px-1 text-[10px] font-bold ${here ? "bg-amber-400 text-slate-900" : "bg-slate-700 text-white"}`}>{i + 1}</span>
                  </button>
                  <span className={`mt-2 px-1 text-xs leading-tight ${here ? "font-bold text-foreground" : "text-muted-foreground"}`}>{T(x.en, x.ar)}</span>
                </li>
              );
            })}
          </ol>
        </div>
      </section>

      {/* the station */}
      <section key={at} className="grid gap-5 lg:grid-cols-5 sh-rise">
        <div className="lg:col-span-3 rounded-2xl border bg-card p-6 sm:p-8 shadow-sm">
          <div className="flex items-center gap-3">
            <span className="flex h-12 w-12 items-center justify-center rounded-xl bg-teal-600/10 text-teal-700 dark:text-teal-300"><s.icon className="h-6 w-6" /></span>
            <div>
              <p className="text-xs font-semibold text-teal-700 dark:text-teal-300">{T(`Station ${at + 1} of ${ROAD.length}`, `المحطة ${at + 1} من ${ROAD.length}`)}</p>
              <h2 className="text-2xl font-bold">{T(s.en, s.ar)}</h2>
            </div>
          </div>
          <p className="mt-5 text-[17px] leading-8">{T(s.what_en, s.what_ar)}</p>

          {s.wrong_ar && (
            <div className="mt-5 flex gap-3 rounded-xl border border-amber-300 bg-amber-50 p-4 text-amber-950 dark:bg-amber-950/30 dark:text-amber-100 dark:border-amber-800">
              <TriangleAlert className="h-5 w-5 shrink-0 text-amber-600 mt-0.5" />
              <p className="text-sm leading-relaxed"><b>{T("If something goes wrong: ", "إذا حدثت مشكلة: ")}</b>{T(s.wrong_en!, s.wrong_ar)}</p>
            </div>
          )}

          <div className="mt-7 flex flex-wrap items-center justify-between gap-3">
            <button type="button" disabled={at === 0} onClick={() => setAt(at - 1)} className="inline-flex items-center gap-2 rounded-lg px-4 py-2 text-sm font-medium text-muted-foreground hover:bg-muted disabled:opacity-30"><Prev className="h-4 w-4" />{T("Previous station", "المحطة السابقة")}</button>
            {at < ROAD.length - 1 ? (
              <button type="button" onClick={() => setAt(at + 1)} className="inline-flex items-center gap-2 rounded-lg bg-teal-600 px-5 py-2.5 text-sm font-semibold text-white shadow hover:bg-teal-700">{T("Next station", "المحطة التالية")}<Next className="h-4 w-4" /></button>
            ) : (
              <span className="inline-flex items-center gap-2 rounded-lg bg-emerald-600 px-5 py-2.5 text-sm font-semibold text-white"><CircleCheck className="h-4 w-4" />{T("You know the whole road", "عرفت الطريق كله")}</span>
            )}
          </div>
        </div>

        <aside className="lg:col-span-2 space-y-4">
          <div className="rounded-2xl border bg-card p-5">
            <p className="flex items-center gap-2 text-xs font-semibold text-muted-foreground"><UserRound className="h-4 w-4" />{T("Who does it", "من يقوم بها")}</p>
            <p className="mt-2 text-lg font-semibold">{T(s.who_en, s.who_ar)}</p>
          </div>
          <div className="rounded-2xl border bg-card p-5">
            <p className="flex items-center gap-2 text-xs font-semibold text-muted-foreground"><MousePointerClick className="h-4 w-4" />{T("The buttons, in order", "الأزرار بالترتيب")}</p>
            <ol className="mt-3 space-y-2">
              {(isRTL ? s.press_ar : s.press_en).map((b, i) => (
                <li key={b} className="flex items-center gap-2 text-sm">
                  <span className="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-slate-100 text-xs font-bold dark:bg-slate-800">{i + 1}</span>
                  <span className="rounded-md border border-slate-300 bg-slate-50 px-2.5 py-1 font-medium shadow-[0_1px_0_#cbd5e1] dark:bg-slate-900 dark:border-slate-700">{b}</span>
                </li>
              ))}
            </ol>
          </div>
          {open ? (
            <Link to={s.page} className="flex items-center justify-between rounded-2xl bg-[#0f2a3d] p-5 text-white transition hover:bg-[#143850]">
              <span><span className="block text-xs text-teal-200">{T("Try it yourself", "جرّبها بنفسك")}</span><span className="block font-semibold">{T("Open this station's page", "افتح صفحة هذه المحطة")}</span></span>
              <Go className="h-5 w-5" />
            </Link>
          ) : (
            <p className="rounded-2xl border border-dashed p-5 text-sm text-muted-foreground">{T("This station belongs to another job: you will not see its page, and that is normal.", "هذه المحطة لوظيفة أخرى، لذلك لن تظهر لك صفحتها، وهذا طبيعي.")}</p>
          )}
        </aside>
      </section>

      {/* words */}
      <section className="rounded-2xl border bg-card p-6 sh-rise" style={{ animationDelay: ".15s" }}>
        <h2 className="flex items-center gap-2 text-lg font-bold"><BookOpen className="h-5 w-5 text-teal-600" />{T("Words you will see", "كلمات ستراها")}</h2>
        <dl className="mt-4 grid gap-x-8 gap-y-4 sm:grid-cols-2">
          {WORDS.map(([wen, war, den, dar]) => (
            <div key={wen} className="border-s-2 border-teal-500/50 ps-3">
              <dt className="font-semibold">{T(wen, war)}</dt>
              <dd className="text-sm text-muted-foreground">{T(den, dar)}</dd>
            </div>
          ))}
        </dl>
      </section>
    </div>
  );
}
