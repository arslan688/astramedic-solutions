// Optional enhancement: select or clear only the currently visible table rows.
document.addEventListener('DOMContentLoaded', () => {
  document.querySelectorAll('.am-cleanup-selection').forEach((form) => {
    const selectAll = form.querySelector('.am-select-page');
    const checkboxes = [...form.querySelectorAll('.am-row-select')];
    if (!selectAll || checkboxes.length === 0) return;
    selectAll.addEventListener('change', () => {
      checkboxes.forEach((checkbox) => { checkbox.checked = selectAll.checked; });
      selectAll.indeterminate = false;
    });
    checkboxes.forEach((checkbox) => checkbox.addEventListener('change', () => {
      const selected = checkboxes.filter((field) => field.checked).length;
      selectAll.checked = selected === checkboxes.length;
      selectAll.indeterminate = selected > 0 && selected < checkboxes.length;
    }));
  });
});
