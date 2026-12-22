// 문의를 화면 이동 없이 보낸다. 실패하면 쓴 내용이 그대로 남는다.
(function () {
  var form = document.getElementById('form'), say = document.getElementById('say'), done = document.getElementById('done');
  if (!form || !window.fetch || !window.AbortController) return;
  var button = form.querySelector('button'), label = button.textContent, busy = false;

  // 같은 문의를 다시 눌러도 메일이 두 통 가지 않게 하는 표. 내용을 고치면 새로 만든다.
  function newToken() {
    var bytes = crypto.getRandomValues(new Uint8Array(16));
    form.elements.token.value = Array.from(bytes, function (b) { return b.toString(16).padStart(2, '0'); }).join('');
  }
  newToken();
  form.addEventListener('input', function () { if (!busy) newToken(); });

  function fail(message) {
    say.textContent = message + ' 쓰신 내용은 그대로 있습니다.';
    say.hidden = false;
    say.scrollIntoView({ block: 'nearest' });
  }

  form.addEventListener('submit', function (event) {
    event.preventDefault();
    if (busy) return;
    var body = new FormData(form), stop = new AbortController();
    var timer = setTimeout(function () { stop.abort(); }, 80000);
    busy = true; button.disabled = true; button.textContent = '보내는 중입니다'; say.hidden = true;
    form.querySelectorAll('input,textarea,select').forEach(function (el) { el.disabled = true; });
    fetch(form.getAttribute('action'), { method: 'POST', body: body, headers: { Accept: 'application/json' }, signal: stop.signal })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (data.ok !== true || !data.number) { fail(data.message || '보내지 못했습니다.'); return; }
        document.getElementById('number').textContent = data.number;
        form.reset(); newToken(); form.hidden = true; done.hidden = false; done.focus();
      })
      .catch(function () { fail('접수됐는지 확인하지 못했습니다. 다시 보내기를 눌러주세요. 이미 접수됐다면 두 번 가지 않습니다.'); })
      .finally(function () {
        clearTimeout(timer); busy = false; button.disabled = false; button.textContent = say.hidden ? label : '다시 보내기';
        form.querySelectorAll('input,textarea,select').forEach(function (el) { el.disabled = false; });
      });
  });
  document.getElementById('again').addEventListener('click', function () { done.hidden = true; form.hidden = false; form.elements.name.focus(); });
})();

// 도시 고르기. 글자를 먼저 보여준 뒤에 3D를 불러오고, 문제가 생기면 사진으로 바꾼다.
(function () {
  var PLACES = ['가게', '창고', '공장', '배송'], STUCK = ['숫자가 서로 달라요', '엑셀에 손으로 옮겨요', '늦게 알아요'];
  // 업종마다 막힌 일 셋: [도시에 뜨는 쪽지 세 장], 정리한 뒤의 쪽지, 답
  var ANSWERS = [
    [[['재고 6개', '재고 11개', '재고 2개'], '재고 6개', '계산대와 창고의 재고를 10분마다 맞춥니다. 서로 다르면 그 물건만 빨갛게 보입니다.'], [['엑셀 1번', '엑셀 2번', '엑셀 3번'], '한 장', '문을 닫으면 가게마다 나온 매출이 한 장에 저절로 모입니다. 밤에 옮겨 적지 않아도 됩니다.'], [['어제 품절', '오늘 품절', '모름'], '지금 앎', '다 팔리기 전에 알려 드립니다. 몇 개 남았을 때 울릴지는 물건마다 정합니다.']],
    [[['128상자', '131상자', '97상자'], '128상자', '들어온 것과 나간 것을 한 줄로 적습니다. 어디서부터 틀렸는지 날짜로 거슬러 볼 수 있습니다.'], [['입고 엑셀', '출고 엑셀', '반품 엑셀'], '한 장', '바코드를 찍으면 입고, 출고, 반품이 한 번에 적힙니다. 세 파일을 따로 열지 않습니다.'], [['3일 묵음', '9일 묵음', '모름'], '지금 앎', '오래 묵은 상자를 아침마다 알려 드립니다. 유통기한이 가까운 것부터 나갑니다.']],
    [[['생산 420', '생산 398', '생산 405'], '생산 405', '기계가 센 수와 사람이 센 수를 나란히 둡니다. 불량으로 뺀 것까지 더해 한 숫자로 맞춥니다.'], [['작업일지', '불량표', '자재표'], '한 장', '현장 태블릿에 한 번만 적으면 일지와 불량표, 자재표가 함께 채워집니다.'], [['어제 멈춤', '1시간 전', '모름'], '지금 앎', '기계가 멈추면 담당자 전화가 먼저 울립니다. 얼마나 자주 멈추는지도 남습니다.']],
    [[['배송 84건', '배송 79건', '배송 91건'], '배송 84건', '주문한 수와 실은 수, 도착한 수를 견줍니다. 빠진 주문이 있으면 떠나기 전에 보입니다.'], [['주문 엑셀', '기사 엑셀', '정산 엑셀'], '한 장', '주문이 들어오면 기사별 목록이 저절로 나뉩니다. 월말 정산표도 같은 숫자로 만듭니다.'], [['30분 늦음', '2시간 늦음', '모름'], '지금 앎', '늦어질 것 같은 배송을 먼저 보여 드립니다. 손님이 전화하기 전에 알릴 수 있습니다.']]
  ];
  var root = document.documentElement, $ = function (id) { return document.getElementById(id); }, canvas = $('cv'), message = document.querySelector('[name=message]'), scene = null, place = 0, stuck = 0, done = false, timer = 0, filled = '';
  function press(id, now) { $(id).querySelectorAll('button').forEach(function (b, i) { b.setAttribute('aria-pressed', String(i === now)); }); }
  function show() { var a = ANSWERS[place][stuck]; $('flip').textContent = done ? '엉킨 모습 보기' : '정리한 모습 보기'; if (scene) scene.set(place, a[0], a[1], done); }
  // 고르면 엉킨 모습을 잠깐 보여준 뒤 저절로 정리한다.
  function draw() {
    press('place', place); press('stuck', stuck); $('answer').textContent = ANSWERS[place][stuck][2]; done = false; show(); clearTimeout(timer);
    if (scene) timer = setTimeout(function () { done = true; show(); }, 2600);
  }
  function button(id, text, click) { var b = document.createElement('button'); b.type = 'button'; b.textContent = text; b.addEventListener('click', function () { click(); draw(); }); $(id).appendChild(b); }
  PLACES.forEach(function (p, i) { button('place', p, function () { place = i; }); });
  STUCK.forEach(function (p, i) { button('stuck', p, function () { stuck = i; }); });
  $('flip').addEventListener('click', function () { clearTimeout(timer); done = !done; show(); });
  $('book').addEventListener('click', function () {
    var text = '하는 일: ' + PLACES[place] + '\n막히는 일: ' + STUCK[stuck] + '\n지금 쓰는 프로그램이나 파일: ';
    if (!message.value || message.value === filled) { message.value = filled = text; message.dispatchEvent(new Event('input', { bubbles: true })); }
    $('ask').scrollIntoView();
  });
  // 미리 채운 글의 빈칸을 적지 않으면 보내지 않는다.
  function check() { message.setCustomValidity(/지금 쓰는 프로그램이나 파일:\s*$/.test(message.value) ? '지금 쓰는 프로그램이나 파일 뒤에 이어서 적어 주세요.' : ''); }
  message.addEventListener('input', check); message.form.addEventListener('reset', function () { setTimeout(check); });
  function flat() { scene = null; root.classList.remove('d3'); draw(); }
  $('dock').hidden = false; draw();   // 고르는 칸은 3D가 없어도 쓸 수 있다.
  if (!root.classList.contains('d3')) return;
  function load() {
    var font = document.fonts ? Promise.race([document.fonts.load('40px Orbit', '물결데이터').catch(function () {}), new Promise(function (r) { setTimeout(r, 2500); })]) : null;
    Promise.all([import('./scene.js'), font]).then(function (all) { return all[0].start(canvas, { still: matchMedia('(prefers-reduced-motion: reduce)').matches, onLost: flat, name: '물결데이터' }); }).then(function (s) { scene = s; draw(); canvas.classList.add('on'); }).catch(flat);
  }
  if (document.readyState === 'complete') load(); else addEventListener('load', load);
})();

// 엑셀 파일이나 구글 시트에 적은 가격과 소식을 보여준다. 읽지 못하면 index.html 에 적힌 내용이 그대로 남는다.
(function () {
  if (!window.fetch) return;
  var last = '';
  // 시트에 적힌 글은 태그로 해석하지 않고 글자로만 넣는다.
  function add(parent, tag, text, name) {
    var el = document.createElement(tag);
    if (text) el.textContent = text;
    if (name) el.className = name;
    parent.appendChild(el);
    return el;
  }
  function drawMenu(items) {
    var box = document.getElementById('ct'), groups = {}; box.textContent = '';
    items.forEach(function (item) {
      var name = item.group || '비용', list = groups['$' + name];
      if (!list) { var one = add(box, 'article'); add(one, 'h3', name); list = groups['$' + name] = add(one, 'ul'); }
      var li = add(list, 'li'), price = item.soldout ? '지금은 받지 않습니다' : /^[\d,]+$/.test(item.price) ? Number(item.price.replace(/,/g, '')).toLocaleString('ko-KR') + '원' : item.price;
      add(li, 'b', item.name); add(li, 'span', item.text, 'd'); add(li, 'span', price, 'p');
    });
  }
  function drawNews(items) {
    var section = document.getElementById('news'), box = section.querySelector('.two > div'), notice = document.getElementById('notice'), top = null;
    box.textContent = ''; section.hidden = !items.length;
    document.querySelector('header nav a[href="#news"]').hidden = !items.length;
    items.forEach(function (item) {
      var one = add(box, 'details'), head = add(one, 'summary', item.title);
      if (item.date) add(head, 'span', item.date);
      if (item.text) add(one, 'p', item.text);
      if (item.top && !top) top = { title: item.title, one: one };
    });
    notice.hidden = !top;
    if (top) { notice.textContent = top.title; notice.onclick = function () { top.one.open = true; }; }
  }
  function draw(data) {
    var now = JSON.stringify([data.menu, data.news]);
    if (now !== last) { last = now; if (data.menu) drawMenu(data.menu); if (data.news) drawNews(data.news); }
    return data;
  }
  function read(url) { return fetch(url, { cache: 'no-store' }).then(function (r) { return r.json(); }).then(draw); }
  // 읽어 둔 내용을 먼저 보여준다. 구글 시트를 쓰고 1분이 지난 것이면 시트를 다시 읽는다.
  read('content.php').then(function (data) { if (data.more) return read('content.php?refresh=1'); }).catch(function () {});
})();
