// GitHub Pages demo only. Production access is enforced by the server.
window.stsPreviewAccess = (() => {
  const norm = value => String(value ?? '').trim().toLowerCase();
  function policy(user) {
    const email = norm(user?.email);
    const role = norm(user?.role);
    const department = norm(user?.department);
    const oversight = ['training_section', 'admin'].includes(role);
    const hod = ['head_of_department','head_of_division'].includes(role);
    const reviewer = oversight || hod || ['general_manager','pengerusi_besar','finance'].includes(role);
    function canReview(row) {
      if (!email || !reviewer || !norm(row.ownerEmail) || norm(row.ownerEmail) === email ||
          norm(row.type || row.form_type) !== 'bpl' || norm(row.status || 'pending') !== 'pending') return false;
      const stage = norm(row.currentStage || row.current_stage || 'training');
      if (['training','training_final'].includes(stage)) {
        return role === 'training_section' || (role === 'admin' && norm(row.ownerRole) !== 'training_section');
      }
      if (role === 'admin') return ['hod','gm','chairman'].includes(stage);
      if (hod) return stage === 'hod' && !!department && department === norm(row.department || row.data?.bahagian);
      return (role === 'general_manager' && stage === 'gm') || (role === 'pengerusi_besar' && stage === 'chairman');
    }
    function decisions(row) {
      if (!email || !reviewer || !Array.isArray(row.reviewHistory)) return [];
      return row.reviewHistory.filter(event => event && (oversight || norm(event.reviewerEmail) === email));
    }
    function visible(row) {
      return !!email && !!row && (oversight || ((reviewer || role === 'staff') &&
        (norm(row.ownerEmail) === email || canReview(row) || decisions(row).length > 0)));
    }
    return { visible, decisions, canReview };
  }
  policy.stages = role => {
    const skipped = {
      head_of_department:['hod'], head_of_division:['hod'],
      general_manager:['hod','gm'], pengerusi_besar:['hod','gm','chairman']
    };
    const omit = Object.hasOwn(skipped, norm(role)) ? skipped[norm(role)] : [];
    return ['training','hod','gm','chairman','training_final'].filter(stage => !omit.includes(stage));
  };
  return policy;
})();
