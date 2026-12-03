(() => {
  const context = window.SEDCO_FORM_CONTEXT || {};
  const role = String(context.role || 'staff').toLowerCase();
  const mode = String(context.mode || 'new').toLowerCase();
  const formType = String(context.formType || '').toUpperCase();
  const currentStage = String(context.currentStage || '').toLowerCase();
  const applicationStatus = String(context.status || '').toLowerCase();

  const aliases = {
    head_of_division: 'head_of_department'
  };

  const normalizedRole = aliases[role] || role;

  const roleLabels = {
    staff: 'Staff / Applicant',
    head_of_department: 'Head of Department',
    training_section: 'Training Department',
    general_manager: 'General Manager',
    pengerusi_besar: 'Pengerusi',
    finance: 'Kewangan',
    admin: 'System Administrator'
  };

  function stageOwner(stage) {
    return {
      training:       'training_section',
      hod:            'head_of_department',
      gm:             'general_manager',
      chairman:       'pengerusi_besar',
      training_final: 'training_section'
      // finance removed from active workflow (kept for legacy display only)
    }[stage] || null;
  }

  function canEdit(owner) {
    const normalizedOwner = aliases[owner] || owner;

    if (formType === 'PKK' && ['new', 'edit'].includes(mode)) {
      return ['staff', 'training_section', 'head_of_department', 'general_manager', 'pengerusi_besar', 'admin'].includes(normalizedRole)
        && normalizedOwner === 'staff';
    }

    if (mode === 'new' && formType === 'BPL') {
      // PHP provides the authenticated authorization decision.
      // Static previews use a role-based fallback without a server session.
      const canSubmit = context.canSubmitBpl === true
        || (context.canSubmitBpl === undefined
          && ['staff', 'training_section', 'head_of_department',
              'general_manager', 'pengerusi_besar', 'admin'].includes(normalizedRole));
      return canSubmit && normalizedOwner === 'staff';
    }

    if (mode === 'review' && formType === 'BPL') {
      if (['approved', 'rejected'].includes(applicationStatus) || currentStage === 'completed') {
        return false;
      }

      if (applicationStatus === 'correction') {
        // Reviewers who applied for training may also correct their own BPL.
        return context.canResubmitCorrection === true && normalizedOwner === 'staff';
      }

      // Do not infer approval rights from a role: Training applicants and
      // administrators cannot review their own requests.
      return context.canReviewCurrentStage === true
        && normalizedOwner === stageOwner(currentStage);
    }

    if (normalizedRole === 'admin') return true;
    return normalizedOwner === normalizedRole;
  }

  function lockSection(section, owner) {
    section.classList.remove('form-section-editable');
    section.classList.add('form-section-locked');
    section.setAttribute('inert', '');
    section.setAttribute('aria-disabled', 'true');

    section.querySelectorAll('input, textarea, select, button').forEach(control => {
      if (control.type === 'hidden') return;
      if (control.classList.contains('form-print-button')) return;
      control.disabled = true;
      control.setAttribute('aria-disabled', 'true');
    });

    const header = section.querySelector('th, .form-section-title');
    const editBadge = header?.querySelector('.form-edit-badge');
    if (editBadge) editBadge.remove();

    if (header && !header.querySelector('.form-lock-badge')) {
      const badge = document.createElement('span');
      badge.className = 'form-lock-badge';
      badge.innerHTML = '<i class="bi bi-lock-fill"></i> ' + (roleLabels[owner] || 'Restricted');
      header.appendChild(badge);
    }
  }

  function unlockSection(section) {
    section.classList.remove('form-section-locked');
    section.classList.add('form-section-editable');
    section.removeAttribute('inert');
    section.removeAttribute('aria-disabled');

    section.querySelectorAll('input, textarea, select, button').forEach(control => {
      if (control.type === 'hidden') return;
      if (control.classList.contains('form-print-button')) return;
      control.disabled = false;
      control.removeAttribute('aria-disabled');
    });

    const header = section.querySelector('th, .form-section-title');
    const lockBadge = header?.querySelector('.form-lock-badge');
    if (lockBadge) lockBadge.remove();

    if (header && !header.querySelector('.form-edit-badge')) {
      const badge = document.createElement('span');
      badge.className = 'form-edit-badge';
      badge.innerHTML = '<i class="bi bi-pencil-square"></i> Your section';
      header.appendChild(badge);
    }
  }

  document.addEventListener('DOMContentLoaded', () => {
    const sections = [...document.querySelectorAll('[data-form-owner]')];

    sections.forEach(section => {
      const owner = String(section.dataset.formOwner || '').toLowerCase();
      const sectionStage = section.dataset.reviewStage || '';

      if (canEdit(owner) && (!sectionStage || sectionStage === currentStage)) {
        unlockSection(section);
      } else {
        lockSection(section, owner);
      }
    });

    const notice = document.querySelector('[data-form-permission-notice]');
    if (notice) {
      const label = roleLabels[normalizedRole] || normalizedRole;
      const ownerForStage = stageOwner(currentStage);
      const stageLabel = roleLabels[ownerForStage] || 'Reviewer';

      if (mode === 'new' && formType === 'BPL') {
        notice.innerHTML = '<i class="bi bi-shield-lock"></i><span><strong>Applicant section open.</strong> Approval sections are greyed out and will unlock only for the assigned reviewer after submission.</span>';
      } else if (mode === 'review' && formType === 'BPL') {
        const editableNow = canEdit(ownerForStage || '');

        if (['approved', 'rejected'].includes(applicationStatus) || currentStage === 'completed') {
          notice.innerHTML = '<i class="bi bi-check2-circle"></i><span><strong>Workflow completed.</strong> This form can only be viewed.</span>';
        } else if (applicationStatus === 'correction' && context.canResubmitCorrection === true) {
          notice.innerHTML = '<i class="bi bi-exclamation-circle"></i><span><strong>Correction requested.</strong> Update the applicant sections highlighted for you, then resubmit. Approval sections remain locked.</span>';
        } else if (editableNow) {
          notice.innerHTML = '<i class="bi bi-pencil-square"></i><span><strong>' + label + '</strong>. Current stage: ' + stageLabel + '. Only your review section is editable; all other sections can only be viewed.</span>';
        } else {
          notice.innerHTML = '<i class="bi bi-lock-fill"></i><span><strong>Current stage: ' + stageLabel + '.</strong> You can view this form, but only the assigned reviewer can edit this stage.</span>';
        }
      } else {
        notice.innerHTML = '<i class="bi bi-shield-lock"></i><span><strong>' + label + '</strong>. Only your section is editable. Other workflow sections are locked.</span>';
      }
    }
  });
})();
