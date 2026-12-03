const q = new URLSearchParams(location.search);
document.getElementById('detail').textContent = q.get('error') ? `Detail: ${q.get('error')}` : '';
const retry = () => window.martDesktop.retry();
document.getElementById('retry').addEventListener('click', retry);
document.getElementById('settings').addEventListener('click', () => window.martDesktop.openSettings());

// coba ulang otomatis setiap 15 detik
let left = 15;
const el = document.getElementById('countdown');
setInterval(() => {
  left -= 1;
  if (left <= 0) {
    left = 15;
    retry();
  }
  el.textContent = `Mencoba lagi otomatis dalam ${left} detik…`;
}, 1000);
