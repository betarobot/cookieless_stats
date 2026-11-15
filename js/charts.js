/**
 * @file
 * Tooltip for the Cookieless Stats SVG charts.
 */

((Drupal, once) => {
  let tooltip = null;

  function getTooltip() {
    if (!tooltip) {
      tooltip = document.createElement('div');
      tooltip.className = 'cls-tooltip';
      tooltip.setAttribute('role', 'tooltip');
      tooltip.hidden = true;
      document.body.appendChild(tooltip);
    }
    return tooltip;
  }

  function show(mark) {
    const tip = getTooltip();
    const series = mark.dataset.series ? `${mark.dataset.series}, ` : '';
    tip.textContent = `${series}${mark.dataset.label}: ${mark.dataset.value}`;
    tip.hidden = false;
    const box = mark.getBoundingClientRect();
    tip.style.left = `${box.left + window.scrollX + box.width / 2 - tip.offsetWidth / 2}px`;
    tip.style.top = `${box.top + window.scrollY - tip.offsetHeight - 6}px`;
  }

  function hide() {
    if (tooltip) {
      tooltip.hidden = true;
    }
  }

  Drupal.behaviors.cookielessStatsCharts = {
    attach(context) {
      once('cls-chart', '.cls-chart svg', context).forEach((svg) => {
        svg.addEventListener('mouseover', (e) => {
          const mark = e.target.closest('[data-value]');
          if (mark) show(mark);
        });
        svg.addEventListener('focusin', (e) => {
          const mark = e.target.closest('[data-value]');
          if (mark) show(mark);
        });
        svg.addEventListener('mouseout', hide);
        svg.addEventListener('focusout', hide);
      });
      once('cls-chart-esc', 'body', context).forEach(() => {
        document.addEventListener('keydown', (e) => {
          if (e.key === 'Escape') hide();
        });
      });
    },
  };
})(Drupal, once);
