// Homepage JavaScript - Cloudflare Management System

// Load stats and recent domains when page loads
document.addEventListener('DOMContentLoaded', function() {
    loadStats();
    loadRecentDomains();
    initializeHomepageFavorites();
});

const HOMEPAGE_FAVORITES_KEY = 'homepageFavoriteFunctions';

function initializeHomepageFavorites() {
    const list = document.getElementById('homepage-favorites-list');
    const clearButton = document.getElementById('clear-homepage-favorites');
    if (!list || !clearButton) return;

    let favorites = [];
    let storageError = null;
    try {
        favorites = readHomepageFavorites();
    } catch (error) {
        storageError = error.message;
    }

    document.querySelectorAll('.feature-card').forEach(card => {
        const link = card.querySelector('a[href]');
        const title = card.querySelector('.card-title');
        if (!link || !title) return;

        const href = getHomepageFavoriteHref(link.getAttribute('href'));
        if (!href) return;

        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-outline-warning btn-sm ms-2 mt-2 homepage-favorite-toggle';
        button.dataset.favoriteHref = href;
        button.addEventListener('click', () => {
            try {
                const index = favorites.findIndex(item => item.href === href);
                if (index >= 0) {
                    favorites.splice(index, 1);
                } else {
                    const icon = card.querySelector('.feature-icon i');
                    favorites.push({
                        href: href,
                        title: title.textContent.trim(),
                        icon: icon ? icon.className : 'fas fa-star'
                    });
                }
                saveHomepageFavorites(favorites);
                storageError = null;
                updateHomepageFavoriteButtons(favorites);
                renderHomepageFavorites(list, favorites);
                clearButton.disabled = favorites.length === 0;
            } catch (error) {
                storageError = error.message;
                renderHomepageFavorites(list, favorites, error.message);
            }
        });

        link.insertAdjacentElement('afterend', button);
    });

    clearButton.addEventListener('click', () => {
        try {
            favorites = [];
            saveHomepageFavorites(favorites);
            storageError = null;
            updateHomepageFavoriteButtons(favorites);
            renderHomepageFavorites(list, favorites);
            clearButton.disabled = true;
        } catch (error) {
            storageError = error.message;
            renderHomepageFavorites(list, favorites, error.message);
        }
    });

    const refreshFavorites = () => {
        try {
            favorites = readHomepageFavorites();
            storageError = null;
        } catch (error) {
            storageError = error.message;
        }
        updateHomepageFavoriteButtons(favorites);
        renderHomepageFavorites(list, favorites, storageError);
        clearButton.disabled = favorites.length === 0 && !storageError;
    };

    window.addEventListener('homepageFavoritesUpdated', refreshFavorites);
    window.addEventListener('storage', event => {
        if (event.key === HOMEPAGE_FAVORITES_KEY || event.key === null) {
            refreshFavorites();
        }
    });

    renderHomepageFavorites(list, favorites, storageError);
    updateHomepageFavoriteButtons(favorites);
    clearButton.disabled = favorites.length === 0 && !storageError;
}

function getHomepageFavoriteHref(value) {
    if (!value) return null;

    try {
        const url = new URL(value, window.location.href);
        if (url.origin !== window.location.origin || !['http:', 'https:'].includes(url.protocol)) {
            return null;
        }
        return `${url.pathname}${url.search}${url.hash}`;
    } catch (error) {
        return null;
    }
}

function readHomepageFavorites() {
    const stored = window.localStorage.getItem(HOMEPAGE_FAVORITES_KEY);
    if (!stored) return [];

    const parsed = JSON.parse(stored);
    if (!Array.isArray(parsed)) {
        throw new Error('Dữ liệu chức năng đã ghim không hợp lệ.');
    }

    return parsed.reduce((items, item) => {
        if (!item || typeof item.title !== 'string' || typeof item.icon !== 'string') return items;
        const href = getHomepageFavoriteHref(item.href);
        if (href && !items.some(saved => saved.href === href)) {
            items.push({ href: href, title: item.title, icon: item.icon });
        }
        return items;
    }, []);
}

function saveHomepageFavorites(favorites) {
    window.localStorage.setItem(HOMEPAGE_FAVORITES_KEY, JSON.stringify(favorites));
    window.dispatchEvent(new Event('homepageFavoritesUpdated'));
}

function updateHomepageFavoriteButtons(favorites) {
    document.querySelectorAll('.homepage-favorite-toggle').forEach(button => {
        const isFavorite = favorites.some(item => item.href === button.dataset.favoriteHref);
        button.innerHTML = isFavorite
            ? '<i class="fas fa-star" aria-hidden="true"></i> Đã ghim'
            : '<i class="far fa-star" aria-hidden="true"></i> Ghim';
        button.setAttribute('aria-pressed', String(isFavorite));
    });
}

function renderHomepageFavorites(container, favorites, errorMessage) {
    container.replaceChildren();

    if (errorMessage) {
        const error = document.createElement('p');
        error.className = 'homepage-favorite-error';
        error.textContent = `Không thể lưu danh sách chức năng: ${errorMessage}`;
        container.appendChild(error);
    }

    if (favorites.length === 0 && !errorMessage) {
        const empty = document.createElement('p');
        empty.className = 'homepage-favorite-empty';
        empty.textContent = 'Chưa có chức năng nào. Nhấn “Ghim” ở chức năng bạn thường dùng.';
        container.appendChild(empty);
        return;
    }

    favorites.forEach(favorite => {
        const item = document.createElement('div');
        item.className = 'homepage-favorite-item';

        const link = document.createElement('a');
        link.className = 'sidebar-link homepage-favorite-link';
        link.href = favorite.href;
        link.title = favorite.title;

        const icon = document.createElement('i');
        icon.className = favorite.icon;
        icon.setAttribute('aria-hidden', 'true');
        link.append(icon, document.createTextNode(favorite.title));

        const removeButton = document.createElement('button');
        removeButton.type = 'button';
        removeButton.className = 'homepage-favorite-remove';
        removeButton.setAttribute('aria-label', `Bỏ ghim ${favorite.title}`);
        removeButton.innerHTML = '<i class="fas fa-times" aria-hidden="true"></i>';
        removeButton.addEventListener('click', () => {
            const toggle = Array.from(document.querySelectorAll('.homepage-favorite-toggle'))
                .find(button => button.dataset.favoriteHref === favorite.href);
            if (toggle) {
                toggle.click();
                return;
            }

            try {
                favorites = favorites.filter(item => item.href !== favorite.href);
                saveHomepageFavorites(favorites);
                updateHomepageFavoriteButtons(favorites);
                renderHomepageFavorites(list, favorites);
                clearButton.disabled = favorites.length === 0;
            } catch (error) {
                storageError = error.message;
                renderHomepageFavorites(list, favorites, error.message);
            }
        });

        item.append(link, removeButton);
        container.appendChild(item);
    });
}

async function loadStats() {
    try {
        const response = await fetch('/?action=home&api=1');
        const data = await response.json();
        
        if (data.success && data.stats) {
            // Hide loading spinners and show stats
            document.querySelectorAll('.loading-spinner').forEach(el => {
                el.style.display = 'none';
            });
            
            // Update stats
            document.getElementById('total-domains').textContent = data.stats.total_zones;
            document.getElementById('active-domains').textContent = data.stats.active_zones;
            document.getElementById('ssl-enabled').textContent = data.stats.ssl_enabled;
            document.getElementById('dns-only').textContent = data.stats.dns_only;
            
            // Show the stats numbers
            document.querySelectorAll('#total-domains, #active-domains, #ssl-enabled, #dns-only').forEach(el => {
                el.style.display = 'block';
            });
            
            // Animate numbers
            animateNumbers();
        }
    } catch (error) {
        console.error('Error loading stats:', error);
        // Hide loading spinners
        document.querySelectorAll('.loading-spinner').forEach(el => {
            el.style.display = 'none';
        });
        // Show error message
        document.querySelectorAll('#total-domains, #active-domains, #ssl-enabled, #dns-only').forEach(el => {
            el.textContent = '!';
            el.style.display = 'block';
        });
    }
}

async function loadRecentDomains() {
    try {
        const response = await fetch('/?action=home&api=1');
        const data = await response.json();
        
        if (data.success && data.recent_zones) {
            const container = document.getElementById('recent-domains-list');
            
            if (data.recent_zones.length === 0) {
                container.innerHTML = `
                    <div class="text-center py-4">
                        <i class="fas fa-inbox fa-3x text-muted mb-3"></i>
                        <p class="text-muted">Chưa có domains nào</p>
                    </div>
                `;
                return;
            }
            
            let html = '';
            data.recent_zones.forEach(zone => {
                const statusClass = zone.status === 'active' ? 'bg-success' : 'bg-warning';
                html += `
                    <div class="domain-item">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <h6 class="mb-1">${zone.name}</h6>
                                <small class="text-muted">
                                    <i class="fas fa-calendar-alt"></i> 
                                    ${new Date(zone.created_on).toLocaleDateString('vi-VN')}
                                </small>
                            </div>
                            <div class="text-end">
                                <span class="domain-status ${statusClass} text-white">
                                    ${zone.status}
                                </span>
                                <br>
                                <small class="text-muted">
                                    Plan: ${zone.plan.name || 'Free'}
                                </small>
                            </div>
                        </div>
                    </div>
                `;
            });
            
            container.innerHTML = html;
        }
    } catch (error) {
        console.error('Error loading recent domains:', error);
        document.getElementById('recent-domains-list').innerHTML = `
            <div class="text-center py-4">
                <i class="fas fa-exclamation-triangle fa-2x text-warning mb-3"></i>
                <p class="text-muted">Không thể tải danh sách domains</p>
            </div>
        `;
    }
}

function refreshStats() {
    // Show loading spinners
    document.querySelectorAll('.loading-spinner').forEach(el => {
        el.style.display = 'block';
    });
    document.querySelectorAll('#total-domains, #active-domains, #ssl-enabled, #dns-only').forEach(el => {
        el.style.display = 'none';
    });
    
    // Reload stats
    loadStats();
    loadRecentDomains();
}

function animateNumbers() {
    // Animate the numbers counting up
    document.querySelectorAll('#total-domains, #active-domains, #ssl-enabled, #dns-only').forEach(el => {
        const target = parseInt(el.textContent);
        let current = 0;
        const increment = target / 20;
        const timer = setInterval(() => {
            current += increment;
            if (current >= target) {
                el.textContent = target;
                clearInterval(timer);
            } else {
                el.textContent = Math.floor(current);
            }
        }, 50);
    });
}