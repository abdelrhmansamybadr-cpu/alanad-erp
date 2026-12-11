/**
 * One plain sentence per page: what the page is for and what you do on it. Shown at the top of the page (PageHelp).
 * The longest matching path wins, so a detail page (/sales/inbound/12) uses its list's text unless it has its own.
 * [en, ar]
 */
const PAGES: Record<string, [string, string]> = {
  "/start": ["", ""],
  "/my/leave": ["Your leave balances and requests. To ask for leave press New request; your manager decides.", "أرصدة إجازاتك وطلباتك. لطلب إجازة اضغط \"طلب جديد\"، ومديرك يقرر."],
  "/my/profile": ["Your employee card and your documents with their expiry dates.", "بطاقتك كموظف ووثائقك مع تواريخ انتهائها."],
  "/it/tickets": ["Your IT problems. Press New ticket, describe the problem, and follow its answer here.", "بلاغاتك التقنية. اضغط \"بلاغ جديد\"، واشرح المشكلة، وتابع الرد هنا."],
  "/settings": ["Your language, password and personal settings.", "لغتك وكلمة المرور وإعداداتك الشخصية."],
  "/team-access": ["As a department head you choose which tabs each member of your team sees.", "كرئيس قسم، تختار الصفحات التي يراها كل فرد في فريقك."],

  "/sales/inbound": ["Client orders that arrived by e-mail (or were typed in). Review → confirm → the store checks stock. Finance can stop an order here.", "طلبيات العملاء التي وصلت بالبريد (أو أُدخلت يدوياً). مراجعة ← تأكيد ← المخزن يفحص الموجود. وتستطيع المالية إيقاف أي طلبية من هنا."],
  "/sales/intake-setup": ["How orders are read: the orders mailbox, each client's names for products, unit weights, and the AI that reads the PDF.", "إعداد قراءة الطلبيات: صندوق البريد، وأسماء المنتجات عند كل عميل، وأوزان الوحدات، والذكاء الذي يقرأ ملف PDF."],
  "/sales/direct": ["Walk-in sales of Low grade goods: weigh, price, take the money.", "البيع المباشر لبضاعة الدرجة Low للزبائن الحاضرين: زِن، وسعّر، واستلم المبلغ."],
  "/sales/clients": ["Everything about one client company: its orders, stock used, losses, money collected and pending, and profit.", "كل شيء عن شركة عميل: طلبياتها، والمخزون المستخدم، والخسائر، والمحصّل والمتبقي، والربح."],
  "/sales/shipments": ["Trucks to clients: load → invoice → exit permit → left the gate → delivered.", "الشاحنات المتجهة للعملاء: تحميل ← فاتورة ← تصريح خروج ← خرجت من البوابة ← تم التسليم."],
  "/sales/invoices": ["Client invoices (with the ZATCA QR code). Open one to print or send it.", "فواتير العملاء (مع رمز ZATCA). افتح أي فاتورة لطباعتها أو إرسالها."],
  "/sales/prices": ["Selling price per kg for each item and grade, for all clients or one client.", "سعر البيع للكيلو لكل صنف ودرجة، لكل العملاء أو لعميل محدد."],
  "/sales/recalls": ["If a batch has a problem after it left: find every client who received it.", "إذا ظهرت مشكلة في دفعة بعد خروجها: اعرف كل عميل استلمها."],
  "/sales": ["Client orders and their status. New orders usually come from \"Orders by e-mail\".", "طلبيات العملاء وحالتها. الطلبيات الجديدة تأتي عادة من \"الطلبيات بالبريد\"."],

  "/procurement/sourcing": ["Purchase lists sent by the store. Finance approves the amount first, then Purchasing gives each item to a buyer.", "قوائم الشراء التي أرسلها المخزن. المالية تعتمد المبلغ أولاً، ثم توزع المشتريات كل صنف على مندوب."],
  "/procurement/my-buying": ["What you must buy, how much and the highest price allowed. After buying, record the seller, weight and price.", "ما يجب أن تشتريه، وكميته، وأعلى سعر مسموح. بعد الشراء سجّل البائع والوزن والسعر."],
  "/procurement/pricing": ["The weekly price meeting: agree this week's buying prices, then press Decide.", "اجتماع الأسعار الأسبوعي: اتفقوا على أسعار شراء هذا الأسبوع ثم اضغط \"اعتماد\"."],
  "/procurement/requests": ["Purchase requests. Only the store sends needs to Purchasing; a manager approves them.", "طلبات الشراء. المخزن وحده يرسل الاحتياجات للمشتريات، والمدير يعتمدها."],
  "/procurement/purchase-orders": ["Orders to suppliers: draft → submitted → approved → received at the gate.", "أوامر الشراء من الموردين: مسودة ← مرسلة ← معتمدة ← مستلمة عند البوابة."],
  "/procurement/market": ["Cash buying in the market: the buyer asks for cash, Finance gives it, the buyer settles with receipts.", "الشراء النقدي من السوق: المندوب يطلب مبلغاً، والمالية تصرفه، والمندوب يسوّي بالإيصالات."],
  "/procurement/entry-permits": ["Permission for a supplier's truck to enter: the store says there is room, the gate lets it in.", "تصريح دخول شاحنة المورد: المخزن يؤكد وجود مكان، والبوابة تسمح بالدخول."],
  "/procurement/fleet": ["The company's trucks and drivers.", "شاحنات الشركة وسائقوها."],
  "/procurement/suppliers": ["Suppliers and sellers: contact details and history.", "الموردون والبائعون: بيانات التواصل والتعاملات السابقة."],
  "/procurement/prices": ["Agreed buying prices per supplier.", "أسعار الشراء المتفق عليها مع كل مورد."],
  "/procurement": ["Buying for the factory. Daily work starts in \"Purchase lists\" (what the store needs bought). Each box below is a count: press it to open the list behind it. New here? Read \"Start here\" in the menu.", "شراء احتياجات المصنع. العمل اليومي يبدأ من \"قوائم الشراء\" (ما يحتاج المخزن شراءه). كل مربع في الأسفل عدد، اضغط عليه لتفتح ما وراءه. جديد هنا؟ اقرأ \"ابدأ من هنا\" في القائمة."],

  "/inventory/receiving": ["Trucks at the gate: weigh, temperature, count, Finance check, quality (good/bad), deal with the seller if bad, then into the store.", "الشاحنات عند البوابة: الوزن، والحرارة، والعدّ، وفحص المالية، والجودة (جيدة/سيئة)، والاتفاق مع البائع إذا كانت سيئة، ثم الدخول للمخزن."],
  "/inventory/sorting": ["Sorting goods into grades (High, M, Low, EX) with the weight of each; quality signs it off.", "فرز البضاعة إلى درجات (High، M، Low، EX) مع وزن كل درجة، والجودة توقّع."],
  "/inventory/returns": ["Goods going back to sellers: the store approves, then records the truck that took them.", "البضاعة الراجعة للبائعين: المخزن يوافق، ثم يسجّل الشاحنة التي أخذتها."],
  "/inventory/use-first": ["Goods closest to expiry. Use these first; red ones are already expired.", "البضاعة الأقرب للانتهاء. استخدمها أولاً، والحمراء منتهية فعلاً."],
  "/inventory/warehouses": ["Cold rooms, their temperature range and alarms.", "غرف التبريد ونطاق حرارتها والإنذارات."],
  "/inventory/products": ["The list of items (products) with their shelf life and whether they need sorting.", "قائمة الأصناف مع مدة صلاحيتها وهل تحتاج فرزاً."],
  "/inventory/adjustments": ["Correct the stock after a count or for damaged goods (needs approval).", "تصحيح المخزون بعد الجرد أو للبضاعة التالفة (يحتاج اعتماداً)."],
  "/inventory/movements": ["Every movement in and out of stock, with who did it.", "كل حركة دخول وخروج من المخزون، ومن قام بها."],
  "/inventory": ["Stock now: how many kg of each item, in which cold room. Goods enter at \"Receiving at the gate\" and the oldest must be used first (\"Use first\").", "المخزون الآن: كم كيلو من كل صنف، وفي أي غرفة تبريد. البضاعة تدخل من \"الاستلام عند البوابة\"، والأقدم يُستخدم أولاً (\"استخدم أولاً\")."],

  "/production/queue": ["Client orders waiting for preparation. Start a preparation order; the store hands over the goods and takes back the results.", "طلبيات العملاء التي تنتظر التجهيز. ابدأ أمر تجهيز، والمخزن يسلّم البضاعة ويستلم النتائج."],
  "/production/packing": ["Packing per the client's contract: choose the box, pack, count boxes, cartons and pallets.", "التعبئة حسب عقد العميل: اختر العبوة، وعبّئ، واحسب العبوات والكراتين والطبليات."],
  "/production/specs": ["How each product is prepared: expected yield and allowed waste.", "طريقة تجهيز كل منتج: الناتج المتوقع والهدر المسموح."],
  "/production/food-safety": ["Food-safety (HACCP) checks and their results.", "فحوصات سلامة الغذاء (HACCP) ونتائجها."],
  "/production/reports": ["Yield and waste of preparation over time.", "الناتج والهدر في التجهيز على مدى الوقت."],
  "/production": ["Preparation orders: approved → in progress → results → the store receives → signed off.", "أوامر التجهيز: معتمد ← جارٍ ← النتائج ← المخزن يستلم ← إقفال."],

  "/accounting/invoices": ["Supplier invoices: match with what was received, then approve.", "فواتير الموردين: طابقها مع ما استُلم ثم اعتمدها."],
  "/accounting/payments": ["Payments to suppliers. Large payments need two approvals.", "الدفعات للموردين. الدفعات الكبيرة تحتاج اعتمادين."],
  "/accounting/receipts": ["Money received from clients.", "المبالغ المستلمة من العملاء."],
  "/accounting/credit-notes": ["Credit notes to clients (returns, price corrections).", "إشعارات دائنة للعملاء (مرتجعات، تصحيح أسعار)."],
  "/accounting/treasury": ["Banks and cash boxes: balances and transfers.", "البنوك والصناديق: الأرصدة والتحويلات."],
  "/accounting/reconciliation": ["Match the bank statement with the system.", "مطابقة كشف البنك مع النظام."],
  "/accounting/petty-cash": ["Petty cash: record what you spent and attach the receipt.", "العهدة النثرية: سجّل ما صرفته وأرفق الإيصال."],
  "/accounting/payroll": ["Monthly salaries and their accounting entries (GOSI included).", "الرواتب الشهرية وقيودها (مع التأمينات)."],
  "/accounting/assets": ["Fixed assets and their depreciation.", "الأصول الثابتة وإهلاكها."],
  "/accounting/budgets": ["Budgets and how much has been spent.", "الموازنات وكم صُرف منها."],
  "/accounting/statements": ["Financial statements: income, balance sheet, cash flow.", "القوائم المالية: الدخل، والميزانية، والتدفق النقدي."],
  "/accounting/closing": ["Closing the month and the VAT return.", "إقفال الشهر وإقرار ضريبة القيمة المضافة."],
  "/accounting/followups": ["Clients who owe money and the follow-up calls.", "العملاء المدينون ومتابعة التحصيل."],
  "/accounting/ledger": ["The journal: every accounting entry.", "دفتر اليومية: كل القيود المحاسبية."],
  "/accounting": ["Finance. The boxes show what waits for your approval: press one to open it. Daily work: approve purchase lists, pay suppliers, collect from clients.", "المالية. المربعات تبين ما ينتظر اعتمادك، اضغط أي مربع لفتحه. العمل اليومي: اعتماد قوائم الشراء، والدفع للموردين، والتحصيل من العملاء."],

  "/hr/employees": ["Employees: their details, contracts and documents.", "الموظفون: بياناتهم وعقودهم ووثائقهم."],
  "/hr/leave": ["Leave requests from all employees: approve or reject.", "طلبات إجازات كل الموظفين: وافق أو ارفض."],
  "/hr/expiry": ["Documents about to expire (iqama, passport, contract). Renew the red ones first.", "الوثائق القريبة من الانتهاء (إقامة، جواز، عقد). جدد الحمراء أولاً."],
  "/hr": ["Employees, leave and documents. Start with leave requests waiting for a decision and documents about to expire.", "الموظفون والإجازات والوثائق. ابدأ بطلبات الإجازة التي تنتظر القرار، ثم الوثائق التي قاربت على الانتهاء."],
  "/it/assets": ["Computers, printers and devices, and who has each one.", "الأجهزة والطابعات، ومع من كل جهاز."],
  "/it": ["All IT tickets: assign them and follow them until solved.", "كل البلاغات التقنية: وزّعها وتابعها حتى تُحل."],
  "/reports": ["Factory reports: open any report and choose the dates.", "تقارير المصنع: افتح أي تقرير واختر التواريخ."],
  "/admin": ["Administration: users, roles, branches, modules and settings.", "الإدارة: المستخدمون، والصلاحيات، والفروع، والأقسام، والإعدادات."],
};

export function pageGuide(path: string): [string, string] | null {
  let best: string | null = null;
  for (const p of Object.keys(PAGES)) if ((path === p || path.startsWith(p + "/")) && (!best || p.length > best.length)) best = p;
  return best && PAGES[best][0] ? PAGES[best] : null;   // an empty text = the page explains itself
}
