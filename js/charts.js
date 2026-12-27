/**
 * @file
 * Tooltip and roving keyboard navigation for the Cookieless Stats SVG charts.
 */

// Attach SVG chart tooltip and keyboard navigation behaviors.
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
    const maxLeft =
      document.documentElement.clientWidth +
      window.scrollX -
      tip.offsetWidth -
      4;
    const centered =
      box.left + window.scrollX + box.width / 2 - tip.offsetWidth / 2;
    const left = Math.max(4, Math.min(maxLeft, centered));
    tip.style.left = `${left}px`;
    tip.style.top = `${Math.max(4, box.top + window.scrollY - tip.offsetHeight - 6)}px`;
  }

  function hide() {
    if (tooltip) {
      tooltip.hidden = true;
    }
  }

  /**
   * Upgrades dense chart marks (line points, heatmap cells) to a single roving
   * Tab stop with arrow-key navigation so keyboard users are not trapped in
   * hundreds of sequential Tab stops.
   *
   * @param {SVGElement} svg
   *   Chart SVG element.
   */
  function setupRovingMarks(svg) {
    const figure = svg.closest('.cls-chart--line, .cls-chart--heatmap');
    if (!figure) {
      return;
    }
    const marks = Array.from(
      svg.querySelectorAll('[tabindex="0"][data-value]'),
    );
    if (marks.length <= 1) {
      return;
    }
    marks.slice(1).forEach((mark) => {
      mark.setAttribute('tabindex', '-1');
    });

    const isHeatmap = figure.classList.contains('cls-chart--heatmap');
    const seriesGroups = figure.classList.contains('cls-chart--line')
      ? svg.querySelectorAll('g').length
      : 1;
    const rowStride = isHeatmap
      ? 24
      : Math.max(1, Math.floor(marks.length / Math.max(1, seriesGroups)));

    svg.addEventListener('keydown', (e) => {
      const current =
        e.target instanceof Element ? e.target.closest('[data-value]') : null;
      const index = current ? marks.indexOf(current) : -1;
      if (index === -1) {
        return;
      }
      let next = -1;
      if (e.key === 'ArrowRight') {
        next = Math.min(marks.length - 1, index + 1);
      } else if (e.key === 'ArrowLeft') {
        next = Math.max(0, index - 1);
      } else if (e.key === 'ArrowDown') {
        next = index + rowStride < marks.length ? index + rowStride : index;
      } else if (e.key === 'ArrowUp') {
        next = index - rowStride >= 0 ? index - rowStride : index;
      } else if (e.key === 'Home') {
        next = 0;
      } else if (e.key === 'End') {
        next = marks.length - 1;
      } else {
        return;
      }
      e.preventDefault();
      if (next !== index) {
        marks[index].setAttribute('tabindex', '-1');
        marks[next].setAttribute('tabindex', '0');
        marks[next].focus();
      }
    });
  }

  Drupal.behaviors.cookielessStatsCharts = {
    attach(context) {
      once('cls-chart', '.cls-chart svg', context).forEach((svg) => {
        setupRovingMarks(svg);
        svg.addEventListener('mouseover', (e) => {
          const mark =
            e.target instanceof Element
              ? e.target.closest('[data-value]')
              : null;
          if (mark) {
            show(mark);
          }
        });
        svg.addEventListener('focusin', (e) => {
          const mark =
            e.target instanceof Element
              ? e.target.closest('[data-value]')
              : null;
          if (mark) {
            show(mark);
          }
        });
        svg.addEventListener('mouseout', hide);
        svg.addEventListener('focusout', hide);
      });
      once('cls-chart-esc', 'body', context).forEach(() => {
        document.addEventListener('keydown', (e) => {
          if (e.key === 'Escape') {
            hide();
          }
        });
      });
    },
  };
})(Drupal, once);
