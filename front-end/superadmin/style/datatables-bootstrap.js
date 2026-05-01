window.SuperAdminDataTables = (() => {
  function getTable(target) {
    if (!target) return null;
    if (typeof target === 'string') {
      return document.querySelector(target);
    }
    return target;
  }

  function canUseDataTables() {
    return Boolean(window.jQuery && window.jQuery.fn && window.jQuery.fn.DataTable);
  }

  function destroy(target) {
    const table = getTable(target);
    if (!table || !canUseDataTables()) return;

    if (window.jQuery.fn.dataTable.isDataTable(table)) {
      window.jQuery(table).DataTable().destroy();
    }
  }

  function init(target, options = {}) {
    const table = getTable(target);
    if (!table || !canUseDataTables()) return null;

    destroy(table);

    return window.jQuery(table).DataTable({
      paging: true,
      pageLength: 10,
      lengthChange: false,
      searching: true,
      ordering: false,
      info: true,
      autoWidth: false,
      responsive: false,
      pagingType: 'simple_numbers',
      order: [],
      dom: "<'datatable-toolbar d-flex justify-content-end align-items-center flex-wrap gap-2 mb-3'f>t<'datatable-footer d-flex justify-content-between align-items-center flex-wrap gap-2 mt-3'ip>",
      language: {
        info: 'Showing _START_ to _END_ of _TOTAL_',
        infoEmpty: 'Showing 0 to 0 of 0',
        emptyTable: 'No data available',
        search: '',
        searchPlaceholder: 'Search table...',
        paginate: {
          previous: 'Prev',
          next: 'Next'
        }
      },
      ...options
    });
  }

  return {
    init,
    destroy
  };
})();
