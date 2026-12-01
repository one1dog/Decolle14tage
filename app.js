// app.js
import { AppConfig } from "./config.js";

const state = {
  teams: [],
  articles: [],
  machines: [],
  cadences: [],
  stopTypes: [],
  orders: [],
  operators: [],
  producedByOrder: {},
  selectedArticle: null,
  selectedMachine: null,
  selectedCadence: 0,
  selectedOrder: null,
  stopsDraft: []
};

function headers(prefer = "return=representation") {
  return {
    "Content-Type": "application/json",
    "apikey": AppConfig.key,
    "Authorization": `Bearer ${AppConfig.key}`,
    "Prefer": prefer
  };
}

async function sbGet(path) {
  if (!AppConfig.isConfigured()) {
    throw new Error("يرجى ضبط إعدادات الاتصال (Project URL و Publishable Key) أولاً.");
  }
  const res = await fetch(`${AppConfig.url}/rest/v1/${path}`, {
    method: "GET",
    headers: headers()
  });
  if (!res.ok) {
    const errText = await res.text();
    throw new Error(`خطأ في القراءة (${res.status}): ${errText}`);
  }
  return res.json();
}

async function sbPost(table, payload) {
  if (!AppConfig.isConfigured()) {
    throw new Error("يرجى ضبط إعدادات الاتصال أولاً.");
  }
  const res = await fetch(`${AppConfig.url}/rest/v1/${table}`, {
    method: "POST",
    headers: headers(),
    body: JSON.stringify(payload)
  });
  if (!res.ok) {
    const errText = await res.text();
    throw new Error(`خطأ في الحفظ في ${table} (${res.status}): ${errText}`);
  }
  return res.json();
}

async function sbPatch(table, filterQuery, payload) {
  if (!AppConfig.isConfigured()) {
    throw new Error("يرجى ضبط إعدادات الاتصال أولاً.");
  }
  const res = await fetch(`${AppConfig.url}/rest/v1/${table}?${filterQuery}`, {
    method: "PATCH",
    headers: headers(),
    body: JSON.stringify(payload)
  });
  if (!res.ok) {
    const errText = await res.text();
    throw new Error(`خطأ في التعديل في ${table} (${res.status}): ${errText}`);
  }
  return res.json();
}

function computeProducedByOrder(sessions, records) {
  const sessionToOrder = {};
  sessions.forEach(s => {
    sessionToOrder[s.id] = Number(s.order_id);
  });

  const totals = {};
  records.forEach(r => {
    const orderId = sessionToOrder[r.session_id];
    if (!orderId) return;
    const qty = Number(r.produced_quantity ?? r.good_quantity ?? 0);
    totals[orderId] = (totals[orderId] || 0) + qty;
  });
  return totals;
}

export async function loadInitialData(keepArticleId = null) {
  const [teams, articles, machines, cadences, stopTypes, orders, operators, sessions, records] = await Promise.all([
    sbGet("teams?select=*&order=id.asc"),
    sbGet("articles?select=*&order=article_ref.asc"),
    sbGet("machines?select=*&order=machine_ref.asc"),
    sbGet("cadence_import?select=*"),
    sbGet("stop_types?select=*&order=id.asc"),
    sbGet("production_orders?select=*&order=id.desc"),
    sbGet("operators?select=*&order=operator_name.asc"),
    sbGet("work_sessions?select=id,order_id"),
    sbGet("production_records?select=session_id,produced_quantity,good_quantity")
  ]);

  state.teams = teams;
  state.articles = articles;
  state.machines = machines;
  state.cadences = cadences;
  state.stopTypes = stopTypes;
  state.orders = orders;
  state.operators = operators;
  state.producedByOrder = computeProducedByOrder(sessions, records);

  renderSelects(keepArticleId);
  if (state.stopsDraft.length === 0) {
    addStopRow();
  }
}

function renderSelects(keepArticleId = null) {
  const teamSelect = document.getElementById("teamSelect");
  const articleSelect = document.getElementById("articleSelect");
  const operatorSelect = document.getElementById("operatorSelect");

  const prevOp = operatorSelect.value;

  teamSelect.innerHTML = state.teams.map(t =>
    `<option value="${t.id}">${t.team_name} (${t.start_time.slice(0, 5)} - ${t.end_time.slice(0, 5)})</option>`
  ).join("");

  articleSelect.innerHTML = `<option value="">-- اختر مرجع القطعة --</option>` + state.articles.map(a =>
    `<option value="${a.id}">${a.article_ref}${a.description ? " - " + a.description : ""}</option>`
  ).join("");

  operatorSelect.innerHTML = `<option value="">-- اختر المشغل --</option>` + state.operators.map(op =>
    `<option value="${op.id}">${op.operator_name}${op.employee_ref ? " (" + op.employee_ref + ")" : ""}</option>`
  ).join("");

  if (prevOp) {
    operatorSelect.value = prevOp;
  }

  if (keepArticleId) {
    articleSelect.value = String(keepArticleId);
    onArticleChange({ autoOpenModal: false });
  }
}

export async function addOperatorToList(event) {
  event.preventDefault();
  try {
    const name = document.getElementById("newOperatorNameInput").value.trim();
    const ref = document.getElementById("newOperatorRefInput").value.trim() || null;

    if (!name) {
      throw new Error("يرجى إدخال اسم المشغل.");
    }

    const created = await sbPost("operators", {
      operator_name: name,
      employee_ref: ref,
      active: 1
    });

    const newOp = created[0];
    state.operators = await sbGet("operators?select=*&order=operator_name.asc");
    renderSelects(state.selectedArticle ? state.selectedArticle.id : null);
    document.getElementById("operatorSelect").value = String(newOp.id);

    document.getElementById("newOperatorNameInput").value = "";
    document.getElementById("newOperatorRefInput").value = "";
    bootstrap.Modal.getInstance(document.getElementById("addOperatorModal")).hide();
    alert(`تمت إضافة المشغل (${newOp.operator_name}) إلى القائمة.`);
  } catch (err) {
    alert(err.message);
  }
}

export function addStopRow(stopTypeId = "", durationMinutes = "") {
  const rowId = `stop_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`;
  state.stopsDraft.push({
    id: rowId,
    stop_type_id: stopTypeId ? String(stopTypeId) : "",
    duration_minutes: durationMinutes !== "" ? String(durationMinutes) : ""
  });
  renderStopsList();
  recalculatePreview();
}

export function removeStopRow(rowId) {
  state.stopsDraft = state.stopsDraft.filter(item => item.id !== rowId);
  if (state.stopsDraft.length === 0) {
    addStopRow();
    return;
  }
  renderStopsList();
  recalculatePreview();
}

function renderStopsList() {
  const container = document.getElementById("stopsContainer");
  const optionsHtml = `<option value="">-- اختر نوع التوقف --</option>` + state.stopTypes.map(s =>
    `<option value="${s.id}" data-excluded="${s.excluded_from_planned_time}">${s.stop_name}</option>`
  ).join("");

  container.innerHTML = state.stopsDraft.map((item, idx) => `
    <div class="row g-2 align-items-center mb-2 stop-item" data-row-id="${item.id}">
      <div class="col-md-6">
        <select class="form-select stop-type-select" data-row-id="${item.id}">
          ${optionsHtml}
        </select>
      </div>
      <div class="col-md-4">
        <input type="number" min="0" step="1" class="form-control stop-duration-input"
               data-row-id="${item.id}" placeholder="المدة (دقائق)" value="${item.duration_minutes}" />
      </div>
      <div class="col-md-2">
        <button type="button" class="btn btn-outline-danger w-100 remove-stop-btn" data-row-id="${item.id}"
                ${state.stopsDraft.length === 1 && idx === 0 ? "" : ""}>حذف</button>
      </div>
    </div>
  `).join("");

  container.querySelectorAll(".stop-type-select").forEach(sel => {
    const rowId = sel.dataset.rowId;
    const found = state.stopsDraft.find(d => d.id === rowId);
    if (found) sel.value = found.stop_type_id;
    sel.addEventListener("change", () => {
      if (found) found.stop_type_id = sel.value;
      recalculatePreview();
    });
  });

  container.querySelectorAll(".stop-duration-input").forEach(inp => {
    const rowId = inp.dataset.rowId;
    const found = state.stopsDraft.find(d => d.id === rowId);
    if (found) found.duration_minutes = inp.value;
    inp.addEventListener("input", () => {
      if (found) found.duration_minutes = inp.value;
      recalculatePreview();
    });
  });

  container.querySelectorAll(".remove-stop-btn").forEach(btn => {
    btn.addEventListener("click", () => removeStopRow(btn.dataset.rowId));
  });
}

function getActiveOrderForArticle(articleId, preferredOrderId = null) {
  const candidates = state.orders.filter(o => Number(o.article_id) === Number(articleId));

  if (preferredOrderId) {
    const preferred = candidates.find(o => Number(o.id) === Number(preferredOrderId));
    if (preferred && preferred.status === "open") {
      const produced = state.producedByOrder[preferred.id] || 0;
      if (produced < Number(preferred.target_quantity || 0)) {
        return preferred;
      }
    }
  }

  // البحث عن أمر مفتوح ولم يكتمل هدفه بعد (الأقدم أولاً للحفاظ على استمراريته حتى يكتمل)
  const openOrdersAsc = [...candidates]
    .filter(o => o.status === "open")
    .sort((a, b) => Number(a.id) - Number(b.id));

  for (const ord of openOrdersAsc) {
    const produced = state.producedByOrder[ord.id] || 0;
    if (produced < Number(ord.target_quantity || 0)) {
      return ord;
    }
  }

  return null;
}

function updateOrderUI(preferredOrderId = null) {
  const articleId = state.selectedArticle ? Number(state.selectedArticle.id) : 0;
  const orderAlert = document.getElementById("orderAlert");

  state.selectedOrder = articleId ? getActiveOrderForArticle(articleId, preferredOrderId) : null;

  if (!articleId) {
    document.getElementById("orderDisplay").value = "";
    orderAlert.classList.add("d-none");
    return;
  }

  if (!state.selectedOrder) {
    const latestOrder = state.orders.find(o => Number(o.article_id) === articleId);
    const lastProduced = latestOrder ? (state.producedByOrder[latestOrder.id] || 0) : 0;
    const lastTarget = latestOrder ? Number(latestOrder.target_quantity || 0) : 0;

    document.getElementById("orderDisplay").value = "لا يوجد أمر تصنيع نشط (OF)";
    orderAlert.className = "alert alert-warning mt-2 mb-0 d-flex justify-content-between align-items-center flex-wrap gap-2";
    const msg = latestOrder && lastProduced >= lastTarget
      ? `تم بلوغ هدف أمر التصنيع السابق (${lastProduced} / ${lastTarget}). يرجى إدخال أمر تصنيع جديد (OF).`
      : `لا يوجد أمر تصنيع (OF) نشط لهذه القطعة. يرجى إنشاؤه وتحديد عدد القطع المطلوب بلوغها.`;
    orderAlert.innerHTML = `
      <span>${msg}</span>
      <button type="button" id="openOrderModalBtn" class="btn btn-sm btn-primary">إنشاء أمر تصنيع جديد (OF)</button>
    `;
  } else {
    const produced = state.producedByOrder[state.selectedOrder.id] || 0;
    const target = Number(state.selectedOrder.target_quantity || 0);
    const remaining = Math.max(0, target - produced);
    const unitWeight = Number(state.selectedArticle?.raw_weight_g || 0);
    const remWeightKg = (remaining * unitWeight) / 1000;

    document.getElementById("orderDisplay").value =
      `${state.selectedOrder.order_ref} | الهدف: ${target} | المنتج: ${produced} | المتبقي: ${remaining} قطعة (${remWeightKg.toFixed(2)} kg)`;

    orderAlert.className = "alert alert-secondary mt-2 mb-0 d-flex justify-content-between align-items-center flex-wrap gap-2 py-2";
    orderAlert.innerHTML = `
      <span>أمر التصنيع نشط ومفتوح (للمالكين فقط: يمكن تعديل العدد المستهدف عند الحاجة).</span>
      <button type="button" id="editOrderTargetBtn" class="btn btn-sm btn-outline-dark">تعديل هدف الأمر (للمالك)</button>
    `;
    orderAlert.classList.remove("d-none");

    document.getElementById("editOrderTargetBtn").addEventListener("click", () => {
      openCreateOrderModal(state.selectedOrder);
    });
  }
  
    
    orderAlert.classList.remove("d-none");
    document.getElementById("openOrderModalBtn").addEventListener("click", () => openCreateOrderModal(null));
  

export function openCreateOrderModal(existingOrder = null) {
  if (!state.selectedArticle) {
    alert("يرجى اختيار القطعة أولاً.");
    return;
  }

  const editingIdInput = document.getElementById("editingOrderIdInput");
  const orderRefInput = document.getElementById("orderRefInput");
  const targetQtyInput = document.getElementById("targetQtyInput");
  const orderNotesInput = document.getElementById("orderNotesInput");
  const warningBox = document.getElementById("orderTargetWarning");

  warningBox.classList.add("d-none");
  warningBox.textContent = "";

  document.getElementById("modalArticleLabel").value =
    `${state.selectedArticle.article_ref}${state.selectedArticle.description ? " - " + state.selectedArticle.description : ""}`;

  if (existingOrder) {
    editingIdInput.value = String(existingOrder.id);
    orderRefInput.value = existingOrder.order_ref;
    orderRefInput.readOnly = true;
    targetQtyInput.value = String(existingOrder.target_quantity || "");
    orderNotesInput.value = existingOrder.notes || "";
  } else {
    const stamp = new Date().toISOString().slice(2, 10).replace(/-/g, "");
    editingIdInput.value = "";
    orderRefInput.value = `OF-${state.selectedArticle.article_ref}-${stamp}`;
    orderRefInput.readOnly = false;
    targetQtyInput.value = "";
    orderNotesInput.value = "";
  }

  new bootstrap.Modal(document.getElementById("createOrderModal")).show();
}

export async function createOrUpdateProductionOrder(event) {
  event.preventDefault();
  try {
    if (!state.selectedArticle) {
      throw new Error("لم يتم تحديد القطعة.");
    }

    const editingId = Number(document.getElementById("editingOrderIdInput").value) || null;
    const orderRef = document.getElementById("orderRefInput").value.trim();
    const targetQty = Number(document.getElementById("targetQtyInput").value);
    const notes = document.getElementById("orderNotesInput").value.trim() || null;
    const warningBox = document.getElementById("orderTargetWarning");

    if (!orderRef) {
      throw new Error("يرجى إدخال مرجع أمر التصنيع (OF).");
    }
    if (!targetQty || targetQty <= 0) {
      throw new Error("يرجى إدخال عدد القطع التي يجب بلوغها (أكبر من 0).");
    }

    const existingSameRef = state.orders.find(
      o => o.order_ref.toLowerCase() === orderRef.toLowerCase() && Number(o.id) !== Number(editingId)
    );
    const alreadyProduced = existingSameRef ? (state.producedByOrder[existingSameRef.id] || 0) : 0;

    if (alreadyProduced > 0 && targetQty < alreadyProduced) {
      warningBox.className = "alert alert-danger mt-2 mb-0";
      warningBox.textContent =
        `تحذير: العدد المدخل (${targetQty}) أصغر من عدد القطع التي أنتجها المشغل بالفعل (${alreadyProduced}) لهذا الأمر! يرجى تعديل الكمية المستهدفة لتكون ${alreadyProduced} أو أكثر.`;
      warningBox.classList.remove("d-none");
      return;
    }

    let savedOrder;
    if (editingId) {
      const updated = await sbPatch("production_orders", `id=eq.${editingId}`, {
        target_quantity: targetQty,
        notes
      });
      savedOrder = updated[0];
    } else {
      const created = await sbPost("production_orders", {
        order_ref: orderRef,
        article_id: Number(state.selectedArticle.id),
        target_quantity: targetQty,
        status: "open",
        started_at: new Date().toISOString().slice(0, 19),
        notes
      });
      savedOrder = created[0];
    }

    state.orders = await sbGet("production_orders?select=*&order=id.desc");
    updateOrderUI(savedOrder.id);

    bootstrap.Modal.getInstance(document.getElementById("createOrderModal")).hide();
    alert(`تم حفظ أمر التصنيع (${savedOrder.order_ref}) بهدف ${savedOrder.target_quantity} قطعة.`);
  } catch (err) {
    alert(err.message);
  }
}

export function onArticleChange(options = { autoOpenModal: true }) {
  const articleId = Number(document.getElementById("articleSelect").value);
  state.selectedArticle = state.articles.find(a => Number(a.id) === articleId) || null;

  const cadenceRow = state.cadences.find(c => Number(c.article_id) === articleId) || null;
  state.selectedMachine = cadenceRow
    ? state.machines.find(m => Number(m.id) === Number(cadenceRow.machine_id)) || null
    : null;
  state.selectedCadence = cadenceRow ? Number(cadenceRow.cadence_value) : 0;

  document.getElementById("machineDisplay").value = state.selectedMachine
    ? `${state.selectedMachine.machine_ref}${state.selectedMachine.machine_name ? " - " + state.selectedMachine.machine_name : ""}`
    : "غير محددة";

  document.getElementById("cadenceDisplay").value = state.selectedCadence
    ? `${state.selectedCadence} pieces/hour`
    : "غير متوفرة";

  updateOrderUI();

  if (options.autoOpenModal !== false && state.selectedArticle && !state.selectedOrder) {
    openCreateOrderModal(null);
  }

  recalculatePreview();
}

function collectValidStops() {
  return state.stopsDraft
    .map(item => {
      const stopType = state.stopTypes.find(s => String(s.id) === String(item.stop_type_id));
      const duration = Math.max(0, Number(item.duration_minutes) || 0);
      return {
        stop_type_id: stopType ? Number(stopType.id) : null,
        excluded: stopType ? Number(stopType.excluded_from_planned_time || 0) === 1 : false,
        duration_minutes: duration
      };
    })
    .filter(s => s.stop_type_id !== null && s.duration_minutes > 0);
}

export function recalculatePreview() {
  const hours = Math.max(0, Number(document.getElementById("hoursInput").value) || 0);
  const goodQty = Math.max(0, Number(document.getElementById("goodQtyInput").value) || 0);
  const rejQty = Math.max(0, Number(document.getElementById("rejQtyInput").value) || 0);
  const totalQty = goodQty + rejQty;

  const validStops = collectValidStops();
  const totalStopMinutes = validStops.reduce((sum, s) => sum + s.duration_minutes, 0);
  const excludedStopMinutes = validStops
    .filter(s => s.excluded)
    .reduce((sum, s) => sum + s.duration_minutes, 0);

  const plannedMinutes = hours * 60;
  const effectiveMinutes = Math.max(0, plannedMinutes - (totalStopMinutes - excludedStopMinutes));
  const theoreticalQty = (effectiveMinutes / 60) * state.selectedCadence;
  const trsPercent = theoreticalQty > 0 ? Math.min(999, (totalQty / theoreticalQty) * 100) : 0;

  const unitWeightG = Number(state.selectedArticle?.raw_weight_g || 0);
  const consumedWeightG = totalQty * unitWeightG;

  document.getElementById("totalStopsMinutesLabel").textContent = `${totalStopMinutes} دقيقة`;
  document.getElementById("trsPreview").textContent = `${trsPercent.toFixed(1)}%`;
  document.getElementById("weightPreview").textContent = `${consumedWeightG.toFixed(2)} g (${(consumedWeightG / 1000).toFixed(3)} kg)`;
}

export async function saveShiftSession(event) {
  event.preventDefault();
  try {
    if (!state.selectedArticle || !state.selectedMachine) {
      throw new Error("تأكد من اختيار القطعة وتوفر الآلة.");
    }

    const operatorId = Number(document.getElementById("operatorSelect").value) || null;
    if (!operatorId) {
      throw new Error("يرجى اختيار المشغل من القائمة (أو إضافته أولاً).");
    }

    if (!state.selectedOrder || state.selectedOrder.status !== "open") {
      openCreateOrderModal(null);
      throw new Error("لا يوجد أمر تصنيع مفتوح لهذه القطعة؛ يرجى إنشاء أمر تصنيع جديد أولاً.");
    }

    const teamId = Number(document.getElementById("teamSelect").value);
    const startDate = document.getElementById("sessionDateInput").value;
    const hours = Math.max(0.1, Number(document.getElementById("hoursInput").value) || 8);
    const goodQty = Math.max(0, Number(document.getElementById("goodQtyInput").value) || 0);
    const rejQty = Math.max(0, Number(document.getElementById("rejQtyInput").value) || 0);
    const totalQty = goodQty + rejQty;
    const notes = document.getElementById("notesInput").value.trim() || null;

    const currentArticleId = state.selectedArticle.id;
    const currentOrderId = state.selectedOrder.id;

    const startIso = `${startDate}T06:00:00`;
    const endDateObj = new Date(new Date(startIso).getTime() + hours * 3600 * 1000);
    const endIso = endDateObj.toISOString().slice(0, 19);

    const sessions = await sbPost("work_sessions", {
      machine_id: state.selectedMachine.id,
      order_id: currentOrderId,
      team_id: teamId,
      operator_id: operatorId,
      started_at: startIso,
      ended_at: endIso,
      status: "completed",
      notes
    });
    const sessionId = sessions[0].id;

    await sbPost("production_records", {
      session_id: sessionId,
      produced_quantity: totalQty,
      good_quantity: goodQty,
      rejected_quantity: rejQty,
      recorded_at: new Date().toISOString().slice(0, 19),
      notes
    });

    const unitWeightG = Number(state.selectedArticle.raw_weight_g || 0);
    const unitLengthMm = Number(state.selectedArticle.piece_length_mm || 0);
    await sbPost("material_consumption", {
      session_id: sessionId,
   
