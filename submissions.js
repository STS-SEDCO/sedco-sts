(() => {
  const STORAGE_KEY = 'sedcoApplications';
  let submissions = [];
  let filter = 'all';
  const reviewer = window.SEDCO_REVIEWER || {};

  const $ = id => document.getElementById(id);

  function escapeHtml(value) {
    return String(value ?? '')
      .replaceAll('&','&amp;')
      .replaceAll('<','&lt;')
      .replaceAll('>','&gt;')
      .replaceAll('"','&quot;')
      .replaceAll("'",'&#039;');
  }

  function load() {
    if (Array.isArray(window.SEDCO_SUBMISSIONS)) {
      submissions = window.SEDCO_SUBMISSIONS;
      return;
    }

    try {
      const stored = JSON.parse(localStorage.getItem(STORAGE_KEY) || '[]');
      submissions = Array.isArray(stored) ? stored : [];
    } catch {
      submissions = [];
    }

    if (location.pathname.toLowerCase().endsWith('.html')) {
      let previewUser = null;
      try {
        previewUser = JSON.parse(localStorage.getItem('sedcoPreviewUser') || 'null');
      } catch {}

      const rawRole = String(previewUser?.role || '').toLowerCase();
      const role = rawRole === 'head_of_division' ? 'head_of_department' : rawRole;
      const email = String(previewUser?.email || '').trim().toLowerCase();
      const department = String(previewUser?.department || '').trim();

      const roleStage = {
        training_section:'training',
        head_of_department:'hod',
        general_manager:'gm',
        pengerusi_besar:'chairman'
      };

      submissions = submissions
        .filter(item => String(item.type || item.form_type || '').toUpperCase() === 'BPL')
        .map(item => {
          const currentStage = String(item.currentStage || item.current_stage || 'training').toLowerCase();
          const itemDepartment = String(item.department || item.data?.bahagian || '').trim();
          const stageForRole = roleStage[role];
          const isTrainingStage = ['training', 'training_final'].includes(currentStage);
          const self = String(item.ownerEmail || '').toLowerCase() === email;
          const trainingApplicant = String(item.ownerRole || '') === 'training_section';
          const roleCanReview = Boolean(email) && !self
            && ['admin','training_section','head_of_department','general_manager','pengerusi_besar'].includes(role)
            && !(trainingApplicant && isTrainingStage && role !== 'training_section')
            && (role === 'admin' || (role === 'training_section' ? isTrainingStage : currentStage === stageForRole))
            && (role !== 'head_of_department' || (department && itemDepartment && department.toLowerCase() === itemDepartment.toLowerCase()));

          return {
            ...item,
            type:'BPL',
            formName:item.formName || 'Permohonan Latihan',
            currentStage,
            department:itemDepartment || 'Unassigned',
            stageLabel:stageMeta(currentStage).label,
            canReview:String(item.status || 'pending').toLowerCase() === 'pending' && roleCanReview,
            reviewUrl:item.reviewUrl || 'bpl.html'
          };
        })
        .filter(item => item.canReview);
    }
  }

  function statusMeta(status) {
    switch (String(status || 'pending').toLowerCase()) {
      case 'approved':
        return { label:'Approved', cls:'approved', icon:'bi-check2-circle' };
      case 'rejected':
        return { label:'Rejected', cls:'rejected', icon:'bi-x-circle' };
      case 'correction':
        return { label:'Needs correction', cls:'correction', icon:'bi-exclamation-circle' };
      case 'cancelled':
        return { label:'Cancelled', cls:'cancelled', icon:'bi-slash-circle' };
      default:
        return { label:'Pending review', cls:'pending', icon:'bi-clock-history' };
    }
  }

  function stageMeta(stage) {
    switch (String(stage || '').toLowerCase()) {
      case 'hod':
        return { label:'Head of Department', cls:'hod', icon:'bi-person-check' };
      case 'training':
        return { label:'Training Department', cls:'training', icon:'bi-briefcase' };
      case 'gm':
        return { label:'General Manager', cls:'gm', icon:'bi-person-badge' };
      case 'chairman':
        return { label:'Pengerusi', cls:'chairman', icon:'bi-award' };
      case 'training_final': return { label: 'Training Final Action', cls: 'training', icon: 'bi-check2-all' };
      case 'finance':
        return { label:'Kewangan', cls:'finance', icon:'bi-cash-stack' };
      case 'completed':
        return { label:'Completed', cls:'completed', icon:'bi-check2-all' };
      default:
        return { label:'Not available', cls:'none', icon:'bi-dash' };
    }
  }

  function formatDate(value, includeTime = false) {
    if (!value) return 'Not available';
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return escapeHtml(value);

    return new Intl.DateTimeFormat('en-MY', includeTime
      ? { day:'2-digit', month:'short', year:'numeric', hour:'2-digit', minute:'2-digit' }
      : { day:'2-digit', month:'short', year:'numeric' }
    ).format(date);
  }

  function isThisWeek(value) {
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return false;

    const now = new Date();
    const day = (now.getDay() + 6) % 7;
    const start = new Date(now);
    start.setHours(0,0,0,0);
    start.setDate(now.getDate() - day);

    return date >= start;
  }

  function updateStats() {
    $('submissionTotal').textContent = submissions.length;
    $('submissionPending').textContent = submissions.filter(x => (x.status || 'pending') === 'pending').length;
    $('submissionReviewed').textContent = submissions.filter(x => x.overdue === true).length;
    $('submissionWeek').textContent = submissions.filter(x => isThisWeek(x.submittedAt)).length;
  }

  function filteredRows() {
    const query = ($('submissionSearch')?.value || '').trim().toLowerCase();
    const stage = $('submissionStage')?.value || 'all';
    const department = $('submissionDepartment')?.value || 'all';
    const date = $('submissionDate')?.value || '';

    return submissions.filter(item => {
      const status = item.status || 'pending';
      if (filter === 'overdue' && item.overdue !== true) return false;
      if (!['all','overdue'].includes(filter) && status !== filter) return false;
      if (stage !== 'all' && String(item.currentStage || '') !== stage) return false;
      if (department !== 'all' && String(item.department || '') !== department) return false;

      if (date) {
        const submitted = new Date(item.submittedAt);
        if (Number.isNaN(submitted.getTime())) return false;
        const localDate = [
          submitted.getFullYear(),
          String(submitted.getMonth()+1).padStart(2,'0'),
          String(submitted.getDate()).padStart(2,'0')
        ].join('-');
        if (localDate !== date) return false;
      }

      if (!query) return true;

      return [
        item.id,
        item.type,
        item.title,
        item.formName,
        item.applicant,
        item.department,
        status,
        item.stageLabel,
        item.currentStage
      ].some(value => String(value || '').toLowerCase().includes(query));
    });
  }

  function render() {
    updateStats();

    const tbody = $('submissionRows');
    const empty = $('submissionEmpty');
    if (!tbody || !empty) return;

    const rows = filteredRows();
    const resultCount = $('submissionResultCount');
    if (resultCount) resultCount.textContent = String(rows.length);

    if (!rows.length) {
      tbody.innerHTML = '';
      empty.classList.remove('d-none');
      const heading = empty.querySelector('h3');
      const copy = empty.querySelector('p');
      if (heading) heading.textContent = submissions.length ? 'No applications match your filters' : 'No approvals waiting';
      if (copy) copy.textContent = submissions.length
        ? 'Try resetting the filters or changing your search.'
        : 'There are currently no BPL applications waiting for your review.';
      return;
    }

    empty.classList.add('d-none');

    tbody.innerHTML = rows.map(item => {
      const meta = statusMeta(item.status);
      const stage = stageMeta(item.currentStage);
      const canRequestCorrection = ['training','hod','training_final'].includes(String(item.currentStage || '').toLowerCase());
      const action = item.canReview
        ? `<div class="submission-action-group">
             <button class="submission-action-view" type="button" data-submission-id="${escapeHtml(item.id)}" title="View application details">
               <i class="bi bi-eye"></i><span>View</span>
             </button>
             <button class="submission-action-btn is-approve" type="button" data-review-decision="approved" data-review-id="${escapeHtml(item.id)}">
               <i class="bi bi-check2"></i><span>Approve</span>
             </button>
             ${canRequestCorrection ? `
             <button class="submission-action-btn is-correction" type="button" data-review-decision="correction" data-review-id="${escapeHtml(item.id)}">
               <i class="bi bi-arrow-counterclockwise"></i><span>Correction</span>
             </button>` : ''}
             <button class="submission-action-btn is-reject" type="button" data-review-decision="rejected" data-review-id="${escapeHtml(item.id)}">
               <i class="bi bi-x-lg"></i><span>Reject</span>
             </button>
           </div>`
        : `<button class="submission-action-view" type="button" data-submission-id="${escapeHtml(item.id)}">
             <i class="bi bi-eye"></i><span>View</span>
           </button>`;

      return `
        <tr>
          <td>
            <div class="submission-ref">${escapeHtml(item.id)}</div>
            <div class="submission-subtext">${formatDate(item.submittedAt, true)}</div>
          </td>
          <td>
            <div class="submission-person">${escapeHtml(item.applicant || 'Guest')}</div>
            <div class="submission-subtext">Applicant</div>
          </td>
          <td>
            <span class="type-pill type-${escapeHtml((item.type || 'form').toLowerCase())}">${escapeHtml(item.type || 'FORM')}</span>
          </td>
          <td>
            <div class="submission-title">${escapeHtml(item.title || item.formName || 'Submission')}</div>
            <div class="submission-subtext">${escapeHtml(item.formName || '')}</div>
          </td>
          <td>
            <span class="status-pill status-${meta.cls}"><i class="bi ${meta.icon}"></i>${meta.label}</span>
          </td>
          <td>
            <span class="submission-stage-pill stage-${stage.cls}"><i class="bi ${stage.icon}"></i>${stage.label}</span>
          </td>
          <td class="text-end">
            ${action}
          </td>
        </tr>
      `;
    }).join('');

    tbody.querySelectorAll('[data-submission-id]').forEach(button => {
      button.addEventListener('click', () => openDetails(button.dataset.submissionId));
    });

    tbody.querySelectorAll('[data-review-decision][data-review-id]').forEach(button => {
      button.addEventListener('click', () => {
        openQuickReview(button.dataset.reviewId, button.dataset.reviewDecision);
      });
    });
  }

  function humanize(key) {
    return String(key || '').replaceAll('_',' ').replace(/\b\w/g, c => c.toUpperCase());
  }

  const DETAIL_LABELS = {
    nama:'Nama',
    bahagian:'Bahagian',
    jawatan:'Jawatan',
    kursus:'Kursus / Seminar',
    tarikh:'Tarikh Permohonan',
    tajuk:'Tajuk Kursus / Seminar',
    penganjur:'Penganjur',
    tarikh_mula:'Tarikh Mula',
    tarikh_tamat:'Tarikh Tamat',
    tempat:'Tempat',
    yuran:'Yuran Kursus',
    kandungan:'Kandungan Kursus',
    tempat_tugas:'Tempat Bertugas',
    kenderaan:'Kenderaan',
    kenderaan_other:'Kenderaan Lain',
    masa_bertolak:'Masa Bertolak',
    masa_kembali:'Masa Kembali',
    pendahuluan:'Pendahuluan',
    ulasan_latihan:'Ulasan Seksyen Training',
    tarikh_latihan:'Tarikh Semakan Training',
    tt_latihan:'Pengesahan Training',
    ulasan_bahagian:'Ulasan HOD',
    tarikh_bahagian:'Tarikh Semakan HOD',
    tt_bahagian:'Pengesahan HOD',
    kelulusan_pgs:'Keputusan GM',
    tarikh_pgs:'Tarikh Keputusan GM',
    tt_pgs:'Pengesahan GM',
    kelulusan_sedco:'Keputusan Pengerusi',
    tarikh_sedco:'Tarikh Keputusan Pengerusi',
    tt_sedco:'Pengesahan Pengerusi',
    bayaran_kursus:'Bayaran Kursus',
    pendahuluan_diterima:'Pendahuluan Diterima',
    telah_didaftar:'Status Pendaftaran',
    tarikh_didaftar:'Tarikh Didaftarkan'
  };

  function detailLabel(key) {
    return DETAIL_LABELS[key] || humanize(key);
  }

  function detailValue(key, value) {
    if (Array.isArray(value)) return value.join(', ');
    if (value === null || value === undefined || String(value).trim() === '') return 'Not provided';

    if (/^tarikh(_|$)/i.test(key) || ['tarikh_mula','tarikh_tamat'].includes(key)) {
      const parsed = new Date(String(value) + (String(value).length === 10 ? 'T00:00:00' : ''));
      if (!Number.isNaN(parsed.getTime())) {
        return new Intl.DateTimeFormat('en-MY', {
          day:'2-digit',
          month:'short',
          year:'numeric'
        }).format(parsed);
      }
    }

    if (key === 'yuran' || key === 'bayaran_kursus') {
      const number = Number(value);
      if (!Number.isNaN(number)) {
        return new Intl.NumberFormat('en-MY', {
          style:'currency',
          currency:'MYR',
          minimumFractionDigits:2
        }).format(number);
      }
    }

    return String(value);
  }

  function isReviewField(key) {
    return [
      'ulasan_latihan','tarikh_latihan','tt_latihan',
      'ulasan_bahagian','tarikh_bahagian','tt_bahagian',
      'kelulusan_pgs','tarikh_pgs','tt_pgs',
      'kelulusan_sedco','tarikh_sedco','tt_sedco',
      'ulasan_final','tarikh_final','tt_final',
      'bayaran_kursus','pendahuluan_diterima','telah_didaftar','tarikh_didaftar'
    ].includes(key);
  }

  function reviewerSummary(item) {
    const data = item?.data || {};
    const course = data.tajuk || data.kursus || item?.title || 'Not available';
    const start = data.tarikh_mula || '';
    const end = data.tarikh_tamat || '';
    const dates = start && end
      ? (formatDate(start) + (end !== start ? ' → ' + formatDate(end) : ''))
      : (start ? formatDate(start) : 'Not available');

    const rawFee = String(data.yuran || '').replace(/[^0-9.]/g,'');
    const feeNumber = Number(rawFee);
    const fee = rawFee && Number.isFinite(feeNumber)
      ? new Intl.NumberFormat('en-MY',{
          style:'currency',
          currency:'MYR',
          minimumFractionDigits:2
        }).format(feeNumber)
      : 'Not available';

    const history = Array.isArray(item?.reviewHistory) ? item.reviewHistory : [];
    const approved = history.filter(entry => String(entry.decision || '').toLowerCase() === 'approved');
    const flags = Array.isArray(item?.qualityFlags) ? item.qualityFlags : [];

    return {
      course,
      dates,
      fee,
      attachments:Number(item?.attachmentCount || 0),
      history,
      approved,
      flags
    };
  }

  function renderReviewerHistory(summary) {
    if (!summary.history.length) {
      return '<span class="reviewer-summary-history-empty"><i class="bi bi-clock-history"></i> No previous approval recorded yet.</span>';
    }

    return summary.history.map(entry => {
      const decision = String(entry.decision || '').toLowerCase();
      const icon = decision === 'approved'
        ? 'bi-check2'
        : (decision === 'correction' ? 'bi-arrow-counterclockwise' : 'bi-x');
      return `
        <span class="reviewer-history-chip is-${escapeHtml(decision || 'pending')}">
          <i class="bi ${icon}"></i>
          ${escapeHtml(stageMeta(entry.stage).label)}
          <small>${escapeHtml(entry.reviewer || '')}${entry.reviewedAt ? ' · ' + escapeHtml(formatDate(entry.reviewedAt)) : ''}</small>
        </span>
      `;
    }).join('');
  }

  function openDetails(id) {
    const item = submissions.find(x => String(x.id) === String(id));
    if (!item) return;

    const meta = statusMeta(item.status);
    const stage = stageMeta(item.currentStage);

    $('submissionModal').dataset.currentSubmissionId = item.id || '';
    $('submissionModalRef').textContent = item.id || 'Submission';
    $('submissionModalTitle').textContent = item.title || item.formName || 'Submission details';
    $('submissionModalStatus').className = `status-pill status-${meta.cls}`;
    $('submissionModalStatus').innerHTML = `<i class="bi ${meta.icon}"></i>${meta.label}`;

    $('submissionModalStageBadge').className = `submission-stage-pill stage-${stage.cls}`;
    $('submissionModalStageBadge').innerHTML = `<i class="bi ${stage.icon}"></i><span id="submissionModalStage">${escapeHtml(stage.label)}</span>`;

    $('submissionModalApplicant').textContent = item.applicant || 'Not available';
    $('submissionModalType').textContent = item.formName || item.type || 'Not available';
    $('submissionModalDate').textContent = formatDate(item.submittedAt, true);
    $('submissionModalDepartment').textContent = item.department || 'Not assigned';

    const summary = reviewerSummary(item);
    $('submissionSummaryCourse').textContent = summary.course;
    $('submissionSummaryDates').textContent = summary.dates;
    $('submissionSummaryFee').textContent = summary.fee;
    $('submissionSummaryAttachments').textContent = summary.attachments + (summary.attachments === 1 ? ' file' : ' files');

    const summaryHistory = $('submissionSummaryHistory');
    if (summaryHistory) summaryHistory.innerHTML = renderReviewerHistory(summary);

    const qualityNode = $('submissionSummaryQuality');
    const flagsNode = $('submissionSummaryFlags');
    if (qualityNode) {
      qualityNode.className = 'reviewer-summary-quality' + (summary.flags.length ? ' is-warning' : ' is-good');
      qualityNode.innerHTML = summary.flags.length
        ? '<i class="bi bi-exclamation-triangle"></i> ' + summary.flags.length + ' check' + (summary.flags.length === 1 ? '' : 's')
        : '<i class="bi bi-shield-check"></i> Data check passed';
    }
    if (flagsNode) {
      flagsNode.hidden = summary.flags.length === 0;
      flagsNode.innerHTML = summary.flags.map(flag => '<span><i class="bi bi-exclamation-circle"></i>' + escapeHtml(flag) + '</span>').join('');
    }

    const isStaticPreview = location.pathname.toLowerCase().endsWith('.html');
    const fallbackForm = String(item.type || '').toUpperCase() === 'BPL'
      ? (isStaticPreview ? 'bpl.html' : 'bpl.php')
      : '#';
    $('submissionModalOpenForm').href = item.reviewUrl || fallbackForm;

    const entries = Object.entries(item.data || {}).filter(([key,value]) => {
      if (isReviewField(key)) return false;
      if (Array.isArray(value)) return value.some(v => String(v || '').trim());
      return String(value || '').trim() !== '';
    });

    $('submissionModalFields').innerHTML = entries.length
      ? entries.map(([key,value]) => `
          <div class="submission-detail-field">
            <span>${escapeHtml(detailLabel(key))}</span>
            <strong>${escapeHtml(detailValue(key, value))}</strong>
          </div>
        `).join('')
      : '<div class="submission-detail-empty">No application information is available.</div>';

    const actions = $('submissionModalActions');
    if (actions) {
      actions.hidden = !item.canReview;
      actions.querySelectorAll('[data-detail-review-decision]').forEach(button => {
        const action = button.dataset.detailReviewDecision;
        button.hidden = action === 'correction'
          && !['training','hod','training_final'].includes(String(item.currentStage || '').toLowerCase());
      });
    }

    bootstrap.Modal.getOrCreateInstance($('submissionModal')).show();
  }

  function openReviewFromDetails(decision) {
    const modal = $('submissionModal');
    const id = modal?.dataset.currentSubmissionId || '';
    if (!id) return;

    const detailsInstance = bootstrap.Modal.getOrCreateInstance(modal);
    detailsInstance.hide();

    const launch = () => {
      modal.removeEventListener('hidden.bs.modal', launch);
      openQuickReview(id, decision);
    };

    modal.addEventListener('hidden.bs.modal', launch);
  }

  function fieldValue(item, name) {
    const value = item?.data?.[name];
    if (Array.isArray(value)) return value[0] ?? '';
    return value ?? '';
  }

  function textField(name, label, value = '', options = {}) {
    const required = options.required !== false;
    const type = options.type || 'text';
    const placeholder = options.placeholder || '';
    const readonly = options.readonly === true;
    const input = type === 'textarea'
      ? `<textarea name="${escapeHtml(name)}" rows="4" ${required ? 'required' : ''} ${readonly ? 'readonly' : ''} placeholder="${escapeHtml(placeholder)}">${escapeHtml(value)}</textarea>`
      : `<input type="${escapeHtml(type)}" name="${escapeHtml(name)}" value="${escapeHtml(value)}" ${required ? 'required' : ''} ${readonly ? 'readonly' : ''} placeholder="${escapeHtml(placeholder)}">`;

    return `<label class="quick-review-field">
      <span>${escapeHtml(label)}${required ? ' <b>*</b>' : ''}</span>
      ${input}
    </label>`;
  }

  function choiceField(name, label, value = '') {
    return `<div class="quick-review-field">
      <span>${escapeHtml(label)} <b>*</b></span>
      <div class="quick-review-choice">
        <label><input type="radio" name="${escapeHtml(name)}" value="Ya" ${String(value) === 'Ya' ? 'checked' : ''} required> Ya</label>
        <label><input type="radio" name="${escapeHtml(name)}" value="Tidak" ${String(value) === 'Tidak' ? 'checked' : ''}> Tidak</label>
      </div>
    </div>`;
  }

  function signatureField(name, label, value = '') {
    const stored = /^data:image\/png;base64,/i.test(String(value || '')) ? String(value) : '';

    return `<div class="quick-review-field quick-review-signature-field">
      <span>${escapeHtml(label)} <b>*</b></span>
      <div class="sts-digital-signature" data-digital-signature data-signature-required="1">
        <div class="sts-signature-pad" data-signature-pad tabindex="0" aria-label="${escapeHtml(label)}">
          <canvas width="900" height="220" data-signature-canvas></canvas>
          <div class="sts-signature-placeholder" data-signature-placeholder>Tandatangan di sini</div>
        </div>
        <input type="hidden" name="${escapeHtml(name)}" value="${escapeHtml(stored)}" data-signature-value>
        <div class="sts-signature-actions">
          <span><i class="bi bi-shield-check"></i> Digital signature</span>
          <button type="button" data-signature-clear><i class="bi bi-eraser"></i> Clear</button>
        </div>
        <div class="sts-signature-error" data-signature-error hidden>Sila tandatangan sebelum hantar.</div>
      </div>
    </div>`;
  }

  function todayMalaysia() {
    const parts = new Intl.DateTimeFormat('en-CA', {
      timeZone:'Asia/Kuala_Lumpur',
      year:'numeric',
      month:'2-digit',
      day:'2-digit'
    }).formatToParts(new Date());
    const map = Object.fromEntries(parts.map(part => [part.type, part.value]));
    return map.year + '-' + map.month + '-' + map.day;
  }

  function correctionTargetFields() {
    const fields = [
      ['kursus','Kursus / Seminar'],
      ['kaitan_kursus','Kaitan Kursus dengan Tugas'],
      ['tarikh_tutup','Tarikh Tutup Pendaftaran'],
      ['pendahuluan_nyatakan','Pendahuluan — Nyatakan'],
      ['tajuk','Tajuk Kursus'],
      ['penganjur','Penganjur'],
      ['tarikh_mula','Tarikh Mula'],
      ['tarikh_tamat','Tarikh Tamat'],
      ['tempat','Tempat Kursus'],
      ['yuran','Yuran'],
      ['kandungan','Kandungan Kursus'],
      ['tempat_tugas','Tempat Bertugas'],
      ['kenderaan','Kenderaan'],
      ['masa_bertolak','Masa Bertolak'],
      ['masa_kembali','Masa Kembali'],
      ['pendahuluan','Pendahuluan']
    ];

    return `
      <div class="quick-review-correction-targets" data-quick-correction-targets>
        <div class="quick-review-correction-target-heading">
          <span><i class="bi bi-bullseye"></i></span>
          <div>
            <strong>Select fields to correct <b>*</b></strong>
            <small>The applicant will see these fields highlighted when the form reopens.</small>
          </div>
        </div>
        <div class="quick-review-correction-target-grid">
          ${fields.map(([name,label]) => `
            <label>
              <input type="checkbox" name="correction_fields[]" value="${escapeHtml(name)}">
              <span>${escapeHtml(label)}</span>
            </label>
          `).join('')}
        </div>
        <div class="quick-review-target-error" data-quick-correction-error hidden>
          Select at least one field that needs correction.
        </div>
      </div>
    `;
  }

  function stageReviewFields(item, decision) {
    const stage = String(item.currentStage || '').toLowerCase();
    const correction = decision === 'correction';
    const reviewerName = String(reviewer.name || '');
    const reviewDate = todayMalaysia();

    if (stage === 'training') {
      if (correction) {
        return correctionTargetFields() + textField(
          'ulasan_latihan',
          'Arahan pembetulan Seksyen Training',
          fieldValue(item, 'ulasan_latihan'),
          { type:'textarea', placeholder:'Nyatakan dengan jelas perkara yang perlu dibetulkan oleh pemohon' }
        );
      }

      return [
        textField('ulasan_latihan', 'Ulasan Seksyen Training', fieldValue(item,'ulasan_latihan'), {
          type:'textarea',
          placeholder:'Masukkan ulasan semakan'
        }),
        textField('tarikh_latihan', 'Tarikh', reviewDate, { type:'date', readonly:true }),
        signatureField('tt_latihan', 'Tandatangan Digital Pegawai', fieldValue(item,'tt_latihan'))
      ].join('');
    }

    if (stage === 'hod') {
      if (correction) {
        return correctionTargetFields() + textField(
          'ulasan_bahagian',
          'Arahan pembetulan HOD',
          fieldValue(item, 'ulasan_bahagian'),
          { type:'textarea', placeholder:'Nyatakan dengan jelas perkara yang perlu dibetulkan oleh pemohon' }
        );
      }

      return [
        textField('ulasan_bahagian', 'Ulasan HOD', fieldValue(item,'ulasan_bahagian'), {
          type:'textarea',
          placeholder:'Masukkan ulasan semakan'
        }),
        textField('tarikh_bahagian', 'Tarikh', reviewDate, { type:'date', readonly:true }),
        signatureField('tt_bahagian', 'Tandatangan Digital HOD', fieldValue(item,'tt_bahagian'))
      ].join('');
    }

    if (stage === 'gm') {
      return [
        textField('tarikh_pgs', 'Tarikh keputusan GM', reviewDate, { type:'date', readonly:true }),
        signatureField('tt_pgs', 'Tandatangan Digital GM', fieldValue(item,'tt_pgs'))
      ].join('');
    }

    if (stage === 'chairman') {
      return [
        textField('tarikh_sedco', 'Tarikh keputusan Pengerusi', reviewDate, { type:'date', readonly:true }),
        signatureField('tt_sedco', 'Tandatangan Digital Pengerusi', fieldValue(item,'tt_sedco'))
      ].join('');
    }

    if (stage === 'training_final') {
      if (correction) {
        return correctionTargetFields() + textField('ulasan_final', 'Arahan pembetulan Training Final', fieldValue(item, 'ulasan_final'), {type:'textarea'});
      }
      return [
        textField('ulasan_final', 'Ulasan / Tindakan Akhir', fieldValue(item, 'ulasan_final'), {type:'textarea'}),
        textField('tarikh_final', 'Tarikh tindakan akhir', reviewDate, {type:'date', readonly:true}),
        signatureField('tt_final', 'Tandatangan Digital Pegawai', fieldValue(item, 'tt_final')),
        textField('bayaran_kursus', 'Bayaran Kursus (RM)', fieldValue(item,'bayaran_kursus'), {
          placeholder:'Contoh: 350.00'
        }),
        choiceField('pendahuluan_diterima', 'Permohonan Pendahuluan Diterima', fieldValue(item,'pendahuluan_diterima')),
        choiceField('telah_didaftar', 'Telah Didaftarkan', fieldValue(item,'telah_didaftar')),
        textField('tarikh_didaftar', 'Tarikh Didaftarkan', reviewDate, {
          type:'date',
          required:false,
          readonly:true
        })
      ].join('');
    }

    return '<div class="quick-review-empty">No quick review fields are available for this stage.</div>';
  }

  function openQuickReview(id, decision) {
    const item = submissions.find(entry => String(entry.id) === String(id));
    if (!item || !item.canReview) return;

    const stage = stageMeta(item.currentStage);
    const decisionMeta = {
      approved: {
        label:'Approve application',
        icon:'bi-check2-circle',
        cls:'is-approve',
        hint:'After approval, this application will move to the next approval stage.'
      },
      correction: {
        label:'Request correction',
        icon:'bi-arrow-counterclockwise',
        cls:'is-correction',
        hint:'The applicant will receive your correction instructions and the application will return to this same stage after resubmission.'
      },
      rejected: {
        label:'Reject application',
        icon:'bi-x-circle',
        cls:'is-reject',
        hint:'This will end the approval workflow for this application.'
      }
    }[decision];

    if (!decisionMeta) return;

    $('quickReviewApplication').value = item.id || '';
    $('quickReviewDecision').value = decision;
    $('quickReviewRef').textContent = item.id || 'BPL Review';
    $('quickReviewTitle').textContent = item.title || 'Review application';
    $('quickReviewApplicant').textContent = item.applicant || 'Not available';
    $('quickReviewStage').textContent = stage.label;

    const summary = reviewerSummary(item);
    if ($('quickReviewSummaryDepartment')) $('quickReviewSummaryDepartment').textContent = item.department || 'Not available';
    if ($('quickReviewSummaryCourse')) $('quickReviewSummaryCourse').textContent = summary.course;
    if ($('quickReviewSummaryDates')) $('quickReviewSummaryDates').textContent = summary.dates;
    if ($('quickReviewSummaryFee')) $('quickReviewSummaryFee').textContent = summary.fee;
    if ($('quickReviewSummaryAttachments')) {
      $('quickReviewSummaryAttachments').textContent = summary.attachments + (summary.attachments === 1 ? ' file' : ' files');
    }
    if ($('quickReviewSummaryQuality')) {
      $('quickReviewSummaryQuality').textContent = summary.flags.length
        ? summary.flags.length + ' warning' + (summary.flags.length === 1 ? '' : 's')
        : 'Passed';
      $('quickReviewSummaryQuality').classList.toggle('is-warning', summary.flags.length > 0);
    }
    if ($('quickReviewSummaryHistory')) {
      $('quickReviewSummaryHistory').textContent = summary.approved.length
        ? summary.approved.map(entry => stageMeta(entry.stage).label).join(' → ')
        : 'None yet';
    }

    $('quickReviewFields').innerHTML = stageReviewFields(item, decision);
    window.SEDCO_SIGNATURES?.init($('quickReviewFields'));

    if (String(item.currentStage || '').toLowerCase() === 'training_final') {
      const registrationDate = $('quickReviewFields')?.querySelector('[name="tarikh_didaftar"]');
      const registrationChoices = [...($('quickReviewFields')?.querySelectorAll('[name="telah_didaftar"]') || [])];

      const syncRegistrationDate = () => {
        if (!registrationDate) return;
        const selected = registrationChoices.find(control => control.checked)?.value || '';
        registrationDate.value = selected === 'Ya' ? todayMalaysia() : '';
      };

      registrationChoices.forEach(control => control.addEventListener('change', syncRegistrationDate));
      syncRegistrationDate();
    }

    $('quickReviewComment').value = '';
    const commentLabel = document.querySelector('label[for="quickReviewComment"]');
    if (commentLabel) {
      if (decision === 'rejected') {
        commentLabel.innerHTML = 'Reason for rejection <b>*</b>';
        $('quickReviewComment').required = true;
        $('quickReviewComment').placeholder = 'Explain clearly why the application is being rejected';
      } else if (decision === 'correction') {
        commentLabel.innerHTML = 'Additional note <span>Optional</span>';
        $('quickReviewComment').required = false;
        $('quickReviewComment').placeholder = 'Optional note in addition to the correction instructions above';
      } else {
        commentLabel.innerHTML = 'Additional review note <span>Optional</span>';
        $('quickReviewComment').required = false;
        $('quickReviewComment').placeholder = 'Add a short note for this decision if needed';
      }
    }
    $('quickReviewHint').textContent = decisionMeta.hint;
    $('quickReviewDecisionBadge').className = 'quick-review-decision ' + decisionMeta.cls;
    $('quickReviewDecisionBadge').innerHTML = `<i class="bi ${decisionMeta.icon}"></i><span>${decisionMeta.label}</span>`;
    $('quickReviewSubmit').className = 'quick-review-submit ' + decisionMeta.cls;
    $('quickReviewSubmit').innerHTML = `<i class="bi ${decisionMeta.icon}"></i> ${decisionMeta.label}`;
    $('quickReviewOpenForm').href = item.reviewUrl || '#';

    bootstrap.Modal.getOrCreateInstance($('quickReviewModal')).show();
  }

  function setFilter(next) {
    filter = next;
    document.querySelectorAll('[data-submission-filter]').forEach(button => {
      button.classList.toggle('active', button.dataset.submissionFilter === next);
    });
    render();
  }

  document.addEventListener('DOMContentLoaded', () => {
    load();

    $('quickReviewForm')?.addEventListener('submit', event => {
      const isStaticPreview = location.pathname.toLowerCase().endsWith('.html');
      const submit = $('quickReviewSubmit');
      if (!submit) return;

      if (isStaticPreview) {
        event.preventDefault();
        const decision = $('quickReviewDecision')?.value || 'approved';
        const id = $('quickReviewApplication')?.value || '';
        const item = submissions.find(entry => String(entry.id) === String(id));

        if (item) {
          if (decision === 'correction') {
            const targets = [...document.querySelectorAll('#quickReviewFields input[name="correction_fields[]"]:checked')]
              .map(field => field.value);

            if (!targets.length) {
              const targetError = document.querySelector('[data-quick-correction-error]');
              if (targetError) targetError.hidden = false;
              document.querySelector('[data-quick-correction-targets]')?.scrollIntoView({
                behavior:'smooth',
                block:'center'
              });
              return;
            }

            item.data = {
              ...(item.data || {}),
              _correction_fields: targets
            };
            item.reviewNote = String($('quickReviewComment')?.value || '').trim()
              || 'Correction requested. Please update the highlighted fields.';
          }

          const stages = ['training', 'hod', 'gm', 'chairman', 'training_final'].filter(stage => {
            const skipped = {head_of_department:['hod'], head_of_division:['hod'], general_manager:['hod','gm'], pengerusi_besar:['hod','gm','chairman']};
            return !(skipped[item.ownerRole] || []).includes(stage);
          });
          const reviewedStage = item.currentStage;
          const nextStage = stages[stages.indexOf(reviewedStage) + 1] || 'completed';
          item.status = decision === 'approved' ? (nextStage === 'completed' ? 'approved' : 'pending') : decision;
          item.currentStage = decision === 'approved' ? nextStage : (decision === 'rejected' ? 'completed' : reviewedStage);
          item.updatedAt = new Date().toISOString();
          let previewUser = {};
          try { previewUser = JSON.parse(localStorage.getItem('sedcoPreviewUser') || '{}'); } catch {}
          item.reviewHistory = [...(item.reviewHistory || []), {stage:reviewedStage, decision, reviewerEmail:previewUser.email, reviewedAt:item.updatedAt}];
          try {
            const all = JSON.parse(localStorage.getItem(STORAGE_KEY) || '[]');
            localStorage.setItem(STORAGE_KEY, JSON.stringify(all.map(row => String(row.id) === String(item.id) ? {...row, ...item} : row)));
          } catch {}
          submissions = submissions.filter(row => row !== item);
          bootstrap.Modal.getOrCreateInstance($('quickReviewModal')).hide();
          render();
        }
        return;
      }

      const decision = $('quickReviewDecision')?.value || '';
      const reviewComment = $('quickReviewComment');

      if (decision === 'correction') {
        const selectedTargets = [...document.querySelectorAll('#quickReviewFields input[name="correction_fields[]"]:checked')];

        if (!selectedTargets.length) {
          event.preventDefault();
          const targetError = document.querySelector('[data-quick-correction-error]');
          if (targetError) targetError.hidden = false;
          document.querySelector('[data-quick-correction-targets]')?.scrollIntoView({
            behavior:'smooth',
            block:'center'
          });
          return;
        }

        const targetError = document.querySelector('[data-quick-correction-error]');
        if (targetError) targetError.hidden = true;
      }
      if (decision === 'rejected' && !String(reviewComment?.value || '').trim()) {
        event.preventDefault();
        reviewComment?.focus();
        reviewComment?.classList.add('is-invalid');
        return;
      }

      reviewComment?.classList.remove('is-invalid');
      submit.disabled = true;
      submit.innerHTML = '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span> Saving...';
    });

    document.querySelectorAll('[data-detail-review-decision]').forEach(button => {
      button.addEventListener('click', () => {
        openReviewFromDetails(button.dataset.detailReviewDecision);
      });
    });

    const departmentSelect = $('submissionDepartment');
    if (departmentSelect) {
      [...new Set(submissions.map(item => item.department).filter(Boolean))]
        .sort((a,b) => String(a).localeCompare(String(b)))
        .forEach(department => {
          const option = document.createElement('option');
          option.value = department;
          option.textContent = department;
          departmentSelect.appendChild(option);
        });
    }

    $('submissionSearch')?.addEventListener('input', render);
    $('submissionStage')?.addEventListener('change', render);
    $('submissionDepartment')?.addEventListener('change', render);
    $('submissionDate')?.addEventListener('change', render);

    $('submissionReset')?.addEventListener('click', () => {
      filter = 'all';
      document.querySelectorAll('[data-submission-filter]').forEach(button => {
        button.classList.toggle('active', button.dataset.submissionFilter === 'all');
      });
      if ($('submissionStage')) $('submissionStage').value = 'all';
      if ($('submissionDepartment')) $('submissionDepartment').value = 'all';
      if ($('submissionDate')) $('submissionDate').value = '';
      if ($('submissionSearch')) $('submissionSearch').value = '';
      render();
      $('submissionSearch')?.focus();
    });

    document.querySelectorAll('[data-submission-filter]').forEach(button => {
      button.addEventListener('click', () => setFilter(button.dataset.submissionFilter));
    });

    render();
  });
})();