(() => {
  'use strict';
  document.documentElement.classList.add('js');
  const menu = document.querySelector('.toggle');
  const nav = document.getElementById('navigation');
  const picker = document.querySelector('.picker');
  const summary = picker.querySelector('summary');
  const choices = [...picker.querySelectorAll('[data-choice]')];
  const rankingWorld = document.getElementById('ranking-world');
  const links = [...nav.querySelectorAll('a')];
  const sections = links.map(link => document.querySelector(link.hash));

  function closeMenu() { menu.setAttribute('aria-expanded','false'); }
  menu.addEventListener('click', () => {
    menu.setAttribute('aria-expanded', String(menu.getAttribute('aria-expanded') !== 'true'));
  });
  document.addEventListener('click', event => {
    if (!menu.contains(event.target)) closeMenu();
    if (!picker.contains(event.target)) picker.open = false;
  });
  document.addEventListener('focusin', event => {
    if (!nav.contains(event.target) && event.target !== menu) closeMenu();
    if (!picker.contains(event.target)) picker.open = false;
  });
  document.addEventListener('keydown', event => {
    if (event.key !== 'Escape') return;
    if (picker.open) { picker.open = false; summary.focus(); }
    else if (menu.getAttribute('aria-expanded') === 'true') { closeMenu(); menu.focus(); }
  });

  function selectWorld(key, updateUrl) {
    const choice = choices.find(item => item.dataset.choice === key);
    if (!choice) return;
    const {name, up, play} = choice.dataset;
    document.querySelectorAll('[data-world-name]').forEach(label => label.textContent = name);
    document.querySelectorAll('summary .dot,.server .dot').forEach(dot => dot.dataset.up = up);
    document.querySelector('[data-state]').textContent = up === '1' ? 'online' : 'offline';
    const button = document.querySelector('.launch');
    if (up === '1') {
      button.href = play;
      button.removeAttribute('aria-disabled');
    } else {
      button.removeAttribute('href');
      button.setAttribute('aria-disabled', 'true');
    }
    button.querySelector('[data-action]').textContent = up === '1' ? 'Enter World' : 'World offline';
    document.querySelectorAll('[data-world]').forEach(panel => panel.hidden = panel.dataset.world !== key);
    choices.forEach(item => item.setAttribute('aria-current',String(item === choice)));
    rankingWorld.value = key;
    if (updateUrl) {
      const url = new URL(location.href);
      url.searchParams.set('world', key);
      history.replaceState(null, '', url);
    }
  }
  const initial = choices.find(item => item.getAttribute('aria-current') === 'true').dataset.choice;
  choices.forEach(item => item.addEventListener('click', event => {
    if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    selectWorld(item.dataset.choice, true);
    picker.open = false;
    summary.focus({preventScroll:true});
  }));
  rankingWorld.addEventListener('change', () => selectWorld(rankingWorld.value, true));
  window.addEventListener('popstate', () => selectWorld(new URL(location.href).searchParams.get('world') || initial, false));

  function markSection() {
    const baseline = document.querySelector('.top').offsetHeight + 44;
    let active = 0;
    sections.forEach((section,i) => {
      if (section.getBoundingClientRect().top <= baseline) active = i;
    });
    const target = location.hash === '#faq' || location.hash === '#rules';
    const bounds = target && document.querySelector(location.hash).getBoundingClientRect();
    if (bounds && bounds.top < innerHeight * .55 && bounds.bottom > baseline) {
      active = links.findIndex(link => link.hash === location.hash);
    }
    links.forEach((link,i) => {
      if (i === active) link.setAttribute('aria-current','location');
      else link.removeAttribute('aria-current');
    });
  }
  window.addEventListener('scroll', markSection, {passive:true});
  window.addEventListener('hashchange', markSection);
  window.addEventListener('resize', markSection);
  markSection();
  if (!matchMedia('(prefers-reduced-motion: reduce)').matches) {
    const embers = document.querySelector('.embers');
    for (let i=0; i<20; i++) {
      const spark = document.createElement('i');
      spark.style.left = (Math.random()*79)+'%';
      spark.style.bottom = (Math.random()*38)+'%';
      spark.style.animationDelay = (-Math.random()*9)+'s';
      spark.style.animationDuration = (5+Math.random()*6)+'s';
      embers.append(spark);
    }
  }
})();
