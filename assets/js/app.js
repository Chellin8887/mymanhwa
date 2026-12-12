document.addEventListener('DOMContentLoaded', () => {
    let lastScrollY = window.scrollY;
    const scrollItems = Array.from(document.querySelectorAll('.scroll-item'));

    // Beri jeda halus (stagger) per kolom agar muncul alami seperti website modern
    scrollItems.forEach((item, idx) => {
        item.style.transitionDelay = `${(idx % 4) * 55}ms`;
    });

    const revealInitial = () => {
        const triggerBottom = window.innerHeight * 0.93;
        scrollItems.forEach(item => {
            if (item.getBoundingClientRect().top < triggerBottom) {
                item.classList.add('fade-in-up');
                item.classList.remove('fade-out-down');
            }
        });
    };

    revealInitial();

    window.addEventListener('scroll', () => {
        const currentScrollY = window.scrollY;
        const scrollingDown = currentScrollY >= lastScrollY;
        const windowHeight = window.innerHeight;

        scrollItems.forEach(item => {
            const rect = item.getBoundingClientRect();
            if (scrollingDown) {
                if (rect.top < windowHeight * 0.93) {
                    item.classList.add('fade-in-up');
                    item.classList.remove('fade-out-down');
                }
            } else {
                // Scroll ke atas: item di area bawah menghilang ke bawah dengan fade-out
                if (rect.top > windowHeight * 0.68 && currentScrollY > 50) {
                    item.classList.remove('fade-in-up');
                    item.classList.add('fade-out-down');
                }
            }
        });

        lastScrollY = currentScrollY <= 0 ? 0 : currentScrollY;
    }, { passive: true });

    // Klik Karya -> Border berubah menjadi Biru Tua dengan animasi interaktif
    document.addEventListener('click', (e) => {
        const card = e.target.closest('.work-card-link');
        if (card) {
            e.preventDefault();
            const targetUrl = card.getAttribute('href');
            card.classList.add('card-clicked');
            setTimeout(() => {
                window.location.href = targetUrl;
            }, 280);
        }
    });

    // Live Prefix Search (Title, Artist, atau Genre)
    const searchInput = document.getElementById('liveSearchInput');
    const searchBy = document.getElementById('liveSearchBy');
    const resultsBox = document.getElementById('liveSearchResults');

    if (searchInput && searchBy && resultsBox) {
        let debounceTimer;

        const runLiveSearch = () => {
            const q = searchInput.value.trim();
            const filter = searchBy.value;

            if (q.length === 0) {
                resultsBox.style.display = 'none';
                resultsBox.innerHTML = '';
                return;
            }

            fetch(`api.php?action=live_search&q=${encodeURIComponent(q)}&by=${encodeURIComponent(filter)}`)
                .then(res => res.json())
                .then(data => {
                    if (!data.results || data.results.length === 0) {
                        resultsBox.innerHTML = `<div class="p-3 text-secondary small">No matches starting with "<strong class="text-white">${escapeHtml(q)}</strong>" in ${escapeHtml(filter)}.</div>`;
                    } else {
                        resultsBox.innerHTML = data.results.map(item => `
                            <a href="work.php?id=${item.id}" class="work-card-link d-flex align-items-center p-2 text-decoration-none text-light border-bottom border-secondary border-opacity-25">
                                <img src="uploads/covers/${escapeHtml(item.cover_image)}" alt="" style="width:42px;height:60px;object-fit:cover;border-radius:8px;" class="me-3">
                                <div class="flex-grow-1 overflow-hidden">
                                    <div class="fw-semibold text-truncate">${escapeHtml(item.title)}</div>
                                    <div class="small text-secondary text-truncate">${escapeHtml(item.category)} &bull; ${escapeHtml(item.artist_name)} &bull; ${escapeHtml(item.genre)}</div>
                                </div>
                                <span class="pill-glass ms-2">${escapeHtml(item.age_rating)}</span>
                            </a>
                        `).join('');
                    }
                    resultsBox.style.display = 'block';
                })
                .catch(() => {
                    resultsBox.style.display = 'none';
                });
        };

        searchInput.addEventListener('input', () => {
            clearTimeout(debounceTimer);
            debounceTimer = setTimeout(runLiveSearch, 140);
        });

        searchBy.addEventListener('change', runLiveSearch);

        document.addEventListener('click', (e) => {
            if (!e.target.closest('#searchContainer')) {
                resultsBox.style.display = 'none';
            }
        });
    }
});

function escapeHtml(text) {
    const div = document.createElement('div');
    div.textContent = text;
    return div.innerHTML;
}

// Toggle Website Mail Popout & Tandai Sudah Dibaca
document.addEventListener('DOMContentLoaded', () => {
    const mailBtn = document.getElementById('mailPopoutBtn');
    const mailPanel = document.getElementById('mailPopoutPanel');
    const mailBadge = document.getElementById('mailUnreadBadge');

    if (mailBtn && mailPanel) {
        mailBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            const isOpening = !mailPanel.classList.contains('show');
            mailPanel.classList.toggle('show');

            if (isOpening && mailBadge) {
                fetch('api.php?action=mark_mails_read', { method: 'POST' })
                    .then(res => res.json())
                    .then(data => {
                        if (data.success) {
                            mailBadge.remove();
                        }
                    })
                    .catch(() => {});
            }
        });

        mailPanel.addEventListener('click', (e) => {
            e.stopPropagation();
        });

        document.addEventListener('click', () => {
            mailPanel.classList.remove('show');
        });
    }
});