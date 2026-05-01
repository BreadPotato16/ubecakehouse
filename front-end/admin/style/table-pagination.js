window.AdminTablePager = (() => {
  function clampPage(page, totalPages) {
    if (totalPages <= 0) return 1;
    return Math.min(Math.max(1, page), totalPages);
  }

  function paginate(items, page, pageSize) {
    const safeItems = Array.isArray(items) ? items : [];
    const safePageSize = Math.max(1, Number(pageSize) || 10);
    const totalItems = safeItems.length;
    const totalPages = Math.max(1, Math.ceil(totalItems / safePageSize));
    const currentPage = clampPage(page, totalPages);
    const start = (currentPage - 1) * safePageSize;

    return {
      items: safeItems.slice(start, start + safePageSize),
      totalItems,
      totalPages,
      currentPage,
      start: totalItems === 0 ? 0 : start + 1,
      end: Math.min(start + safePageSize, totalItems)
    };
  }

  function render(container, summary, onPageChange) {
    if (!container) return;

    const totalPages = summary.totalPages || 1;
    const currentPage = clampPage(summary.currentPage || 1, totalPages);

    if ((summary.totalItems || 0) <= 0) {
      container.innerHTML = '';
      return;
    }

    const buttons = [];
    buttons.push(`
      <button class="pagination-btn" data-page="${currentPage - 1}" ${currentPage === 1 ? 'disabled' : ''}>Prev</button>
    `);

    for (let page = 1; page <= totalPages; page += 1) {
      buttons.push(`
        <button class="pagination-btn ${page === currentPage ? 'active' : ''}" data-page="${page}">
          ${page}
        </button>
      `);
    }

    buttons.push(`
      <button class="pagination-btn" data-page="${currentPage + 1}" ${currentPage === totalPages ? 'disabled' : ''}>Next</button>
    `);

    container.innerHTML = `
      <div class="pagination-summary">
        Showing ${summary.start}-${summary.end} of ${summary.totalItems}
      </div>
      <div class="pagination-controls">
        ${buttons.join('')}
      </div>
    `;

    container.querySelectorAll('[data-page]').forEach(button => {
      button.addEventListener('click', () => {
        const nextPage = Number(button.dataset.page);
        if (!Number.isFinite(nextPage) || nextPage < 1 || nextPage > totalPages || nextPage === currentPage) {
          return;
        }
        onPageChange(nextPage);
      });
    });
  }

  return {
    paginate,
    render
  };
})();
