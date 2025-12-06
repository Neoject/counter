const { createApp, ref, onMounted, computed, watch } = Vue;

createApp({
    setup() {
        const auth = ref({
            name: '',
            username: '',
            password: '',
            display_name: '',
            role: '',
            error: null
        });

        const isAuthenticated = ref(false);
        const isAdmin = ref(false);
        const showRegister = ref(false);
        const addVisible = ref(false);
        const listVisible = ref(false);

        const checkAuth = async () => {
            const cookies = document.cookie.split(';');
            for (const cookie of cookies) {
                const [name, value] = cookie.trim().split('=');
                if (name === 'urine_tracker_auth') {
                    const username = decodeURIComponent(value);

                    try {
                        const response = await fetch(API_URL, {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json',
                                'Authorization': `Bearer ${username}`
                            },
                            body: JSON.stringify({
                                action: 'verify'
                            })
                        });

                        if (response.ok) {
                            const data = await response.json();
                            isAuthenticated.value = true;
                            auth.value.username = username;
                            auth.value.display_name = data.display_name;
                            auth.value.role = data.role || 'user';
                            isAdmin.value = data.role === 'admin';
                            await loadEntries();
                            await startNotifications();
                        } else {
                            logout();
                        }
                    } catch (err) {
                        logout();
                    }
                    break;
                }
            }
        };

        const login = async () => {
            try {
                if (!auth.value.username || !auth.value.password) {
                    auth.value.error = 'Пожалуйста, введите логин и пароль';
                    return;
                }

                console.log('Attempting login to:', API_URL); // Debug log

                const response = await fetch(API_URL, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json'
                    },
                    body: JSON.stringify({
                        action: 'login',
                        username: auth.value.username,
                        password: auth.value.password
                    })
                });

                const data = await response.json();

                if (response.ok && data.success) {
                    const expires = new Date();
                    expires.setDate(expires.getDate() + 7);
                    const token = data.api_token || data.username;
                    document.cookie = `urine_tracker_auth=${encodeURIComponent(token)}; expires=${expires.toUTCString()}; path=/`;
                    isAuthenticated.value = true;
                    auth.value.error = null;
                    auth.value.display_name = data.display_name;
                    auth.value.role = data.role || 'user';
                    isAdmin.value = data.role === 'admin';
                    await loadEntries();
                    await startNotifications();
                } else {
                    auth.value.error = data.error || 'Неверный логин или пароль';
                }
            } catch (err) {
                console.error('Login error:', err); // Debug log
                if (err.name === 'TypeError' && err.message.includes('Failed to fetch')) {
                    auth.value.error = 'Ошибка сети. Проверьте подключение к интернету и попробуйте снова.';
                } else {
                    auth.value.error = 'Ошибка при входе: ' + err.message;
                }
            }
        };

        const register = async () => {
            try {
                if (!auth.value.username || !auth.value.password || !auth.value.display_name) {
                    auth.value.error = 'Пожалуйста, заполните все поля';
                    return;
                }

                const response = await fetch(API_URL, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json'
                    },
                    body: JSON.stringify({
                        action: 'register',
                        username: auth.value.username,
                        password: auth.value.password,
                        display_name: auth.value.display_name
                    })
                });

                const data = await response.json();

                if (response.ok && data.success) {
                    const expires = new Date();
                    expires.setDate(expires.getDate() + 7);
                    const token = data.api_token || data.username;
                    document.cookie = `urine_tracker_auth=${encodeURIComponent(token)}; expires=${expires.toUTCString()}; path=/`;
                    isAuthenticated.value = true;
                    auth.value.error = null;
                    auth.value.display_name = data.display_name;
                    auth.value.role = data.role || 'user';
                    isAdmin.value = data.role === 'admin';
                    showRegister.value = false;
                    await loadEntries();
                    await startNotifications();
                } else {
                    auth.value.error = data.error || 'Ошибка при регистрации';
                }
            } catch (err) {
                console.error('Register error:', err);
                if (err.name === 'TypeError' && err.message.includes('Failed to fetch')) {
                    auth.value.error = 'Ошибка сети. Проверьте подключение к интернету и попробуйте снова.';
                } else {
                    auth.value.error = 'Ошибка при регистрации: ' + err.message;
                }
            }
        };

        const logout = () => {
            document.cookie = 'urine_tracker_auth=; expires=Thu, 01 Jan 1970 00:00:00 UTC; path=/;';
            isAuthenticated.value = false;
            isAdmin.value = false;
            auth.value.username = '';
            auth.value.password = '';
            auth.value.display_name = '';
            auth.value.role = '';
            entries.value = [];
            showRegister.value = false;
            stopNotifications();
        };

        const getCurTime = () => {
            const now = new Date();
            const hours = String(now.getHours()).padStart(2, '0');
            const minutes = String(now.getMinutes()).padStart(2, '0');
            return `${hours}:${minutes}`
        };
        const getCurDate = () => {
            const today = new Date();
            const year = today.getFullYear();
            const month = String(today.getMonth() + 1).padStart(2, '0');
            const day = String(today.getDate()).padStart(2, '0');
            return `${year}-${month}-${day}`;
        };
        const entries = ref([]);
        const newEntry = ref({
            date: getCurDate(),
            time: getCurTime(),
            count: null
        });
        const loading = ref(false);
        const error = ref(null);
        const sort = ref('down');
        let selectedTotal = ref(0);
        let selected = ref([]);
        let selectedItems = ref({});
        let darkTheme = ref(localStorage.getItem('theme') === 'true');
        let hidden = ref(true);
        let notificationInterval = ref(null);
        let daySortModes = ref({}); // { date: { type: 'time'|'count', order: 'asc'|'desc' } }

        addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                addEntry().then(r => null);
            }
        })

        const API_URL = 'api.php';

        const entryCount = computed(() => entries.value.length);

        const totalShown = computed(() => {
            return isAuthenticated.value && selectedTotal.value > 0 && entries.value.length > 1;
        });

        const loadEntries = async () => {
            if (!isAuthenticated.value) return;

            try {
                loading.value = true;
                const response = await fetch(API_URL, {
                    headers: {
                        'Authorization': `Bearer ${getCookie('urine_tracker_auth')}`
                    }
                });

                if (!response.ok) {
                    if (response.status === 401) {
                        logout();
                        return;
                    }
                    throw new Error('Failed to load entries');
                }

                const data = await response.json();

                entries.value = data.map(group => ({
                    ...group,
                    date: normalizeDate(group.date)
                }));

                sortEntries();
            } catch (err) {
                error.value = err.message;
            } finally {
                loading.value = false;
            }
        };

        const getCookie = (name) => {
            const value = `; ${document.cookie}`;
            const parts = value.split(`; ${name}=`);
            if (parts.length === 2) return parts.pop().split(';').shift();
        };

        const addEntry = async () => {
            const entryToSend = {
                ...newEntry.value,
                date: normalizeDate(newEntry.value.date)
            };

            if (!newEntry.value.time || newEntry.value.count === null || !newEntry.value.date) {
                error.value = 'Пожалуйста, заполните все поля';
                return;
            }

            try {
                loading.value = true;
                error.value = null;
                const response = await fetch(API_URL, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Authorization': `Bearer ${getCookie('urine_tracker_auth')}`
                    },
                    body: JSON.stringify({
                        action: 'create',
                        date: newEntry.value.date,
                        time: newEntry.value.time,
                        count: newEntry.value.count
                    })
                });

                if (!response.ok) {
                    if (response.status === 401) {
                        logout();
                        return;
                    }
                    throw new Error('Failed to add entry');
                }

                newEntry.value.count = null;
                await loadEntries();
                // Перезапустить уведомления с новым интервалом после добавления записи
                if (isAuthenticated.value) {
                    await startNotifications();
                }
            } catch (err) {
                error.value = err.message;
                console.error(err);
            } finally {
                loading.value = false;
            }
        };

        const deleteEntry = async (id) => {
            try {
                const confirmed = window.confirm('Вы уверены?');
                if (!confirmed) return;

                loading.value = true;
                error.value = null;

                const response = await fetch(API_URL, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Authorization': `Bearer ${getCookie('urine_tracker_auth')}`
                    },
                    body: JSON.stringify({
                        action: 'update',
                        id: id,
                        data: {
                            status: 1
                        }
                    })
                });

                if (!response.ok) {
                    if (response.status === 401) {
                        logout();
                        return;
                    }
                    throw new Error('Failed to delete entry');
                }

                entries.value = entries.value.map(dateGroup => {
                    const filteredEntries = dateGroup.entries.filter(entry => entry.id !== id);

                    if (filteredEntries.length === 0) {
                        return null;
                    }

                    return {
                        ...dateGroup,
                        entries: filteredEntries,
                        total: filteredEntries.reduce((sum, entry) => sum + entry.count, 0)
                    };
                }).filter(Boolean);

            } catch (err) {
                error.value = err.message;
                console.error(err);
            } finally {
                loading.value = false;
            }
        };

        const changeSort = () => {
            sort.value = sort.value === 'up' ? 'down' : 'up';
            sortEntries();
        }

        const sortEntries = () => {
            const parseDate = (dateStr) => {
                let completeDate = dateStr;
                if (dateStr.match(/^\d{2}-\d{2}$/)) {
                    completeDate = `${new Date().getFullYear()}-${dateStr}`;
                }

                const parts = completeDate.split('-');
                return new Date(parts[0], parts[1] - 1, parts[2]);
            };

            entries.value = [...entries.value].sort((a, b) => {
                const dateA = parseDate(a.date);
                const dateB = parseDate(b.date);
                return sort.value === 'up' ? dateA - dateB : dateB - dateA;
            });

            sortEntriesInsideGroups();
        }

        const sortEntriesInsideGroups = () => {
            entries.value = entries.value.map(group => {
                const date = group.date;
                const sortMode = daySortModes.value[date] || { type: 'time', order: 'desc' };

                let sortedEntries = [...group.entries];

                if (sortMode.type === 'time') {
                    sortedEntries.sort((a, b) => {
                        const timeA = a.time.split(':').map(Number);
                        const timeB = b.time.split(':').map(Number);
                        const timeAValue = timeA[0] * 60 + timeA[1];
                        const timeBValue = timeB[0] * 60 + timeB[1];

                        if (sortMode.order === 'asc') {
                            return timeAValue - timeBValue;
                        } else {
                            return timeBValue - timeAValue;
                        }
                    });
                } else if (sortMode.type === 'count') {
                    sortedEntries.sort((a, b) => {
                        if (sortMode.order === 'asc') {
                            return a.count - b.count;
                        } else {
                            return b.count - a.count;
                        }
                    });
                }

                return {
                    ...group,
                    entries: sortedEntries
                };
            });
        }

        const normalizeDate =(dateStr) => {
            if (dateStr.match(/^\d{4}-\d{2}-\d{2}$/)) return dateStr;
            if (dateStr.match(/^\d{2}-\d{2}$/)) return `${new Date().getFullYear()}-${dateStr}`;
            return dateStr;
        }

        const select = (date, total) => {
            if (selected.value.includes(date)) {
                selected.value = selected.value.filter(d => d !== date);
                delete selectedItems.value[date];
            } else {
                selected.value.push(date);
                selectedItems.value[date] = true;
            }
        };



        const clearTotal = () => {
            selected.value = [];
        }

        const calculated = (value) => {
            if (selectedTotal) {
                console.log(value);
                console.log(true);
            }
        }

        const showAll = () => {
            hidden.value = false;
        }

        const visibleEntries = computed(() => {
            if (hidden.value) {
                return entries.value.slice(0, 5);
            }
            return entries.value;
        });

        const toggleTheme = (isDark) => {
            darkTheme.value = isDark;
            localStorage.setItem('theme', isDark);
        };

        const collapsedGroups = ref([]);

        const toggleView = (index) => {
            collapsedGroups.value[index] = !collapsedGroups.value[index];
        };

        const toggleDaySort = (date, event) => {
            event.stopPropagation();
            const currentMode = daySortModes.value[date] || { type: 'time', order: 'desc' };

            // Цикл: time desc -> time asc -> count desc -> count asc -> time desc
            if (currentMode.type === 'time' && currentMode.order === 'desc') {
                daySortModes.value[date] = { type: 'time', order: 'asc' };
            } else if (currentMode.type === 'time' && currentMode.order === 'asc') {
                daySortModes.value[date] = { type: 'count', order: 'desc' };
            } else if (currentMode.type === 'count' && currentMode.order === 'desc') {
                daySortModes.value[date] = { type: 'count', order: 'asc' };
            } else {
                daySortModes.value[date] = { type: 'time', order: 'desc' };
            }

            sortEntriesInsideGroups();
        };

        const getDaySortIcon = (date) => {
            const sortMode = daySortModes.value[date] || { type: 'time', order: 'desc' };
            if (sortMode.type === 'time') {
                return sortMode.order === 'asc' ? '↑' : '↓';
            } else {
                return sortMode.order === 'asc' ? '↑' : '↓';
            }
        };

        const getDaySortTitle = (date) => {
            const sortMode = daySortModes.value[date] || { type: 'time', order: 'desc' };
            const typeText = sortMode.type === 'time' ? 'времени' : 'количеству';
            const orderText = sortMode.order === 'asc' ? 'возрастанию' : 'убыванию';
            return `Сортировка по ${typeText} (${orderText})`;
        };

        const arrowClass = (index) => {
            return collapsedGroups.value[index] ? 'arrow-collapsed' : 'arrow-expanded';
        };

        // Admin functionality
        const showAdminPanel = ref(false);
        const users = ref([]);
        const newUser = ref({
            username: '',
            password: '',
            display_name: '',
            role: 'user'
        });
        const adminError = ref(null);
        const adminLoading = ref(false);

        const loadUsers = async () => {
            if (!isAdmin.value) return;

            try {
                adminLoading.value = true;
                adminError.value = null;
                const response = await fetch(API_URL, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Authorization': `Bearer ${getCookie('urine_tracker_auth')}`
                    },
                    body: JSON.stringify({
                        action: 'list_users'
                    })
                });

                if (!response.ok) {
                    if (response.status === 401) {
                        logout();
                        return;
                    }
                    throw new Error('Failed to load users');
                }

                const data = await response.json();
                users.value = data.users;
            } catch (err) {
                adminError.value = err.message;
            } finally {
                adminLoading.value = false;
            }
        };
        const createUser = async () => {
            if (!isAdmin.value) return;

            try {
                adminLoading.value = true;
                adminError.value = null;

                const response = await fetch(API_URL, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Authorization': `Bearer ${getCookie('urine_tracker_auth')}`
                    },
                    body: JSON.stringify({
                        action: 'create_user',
                        username: newUser.value.username,
                        password: newUser.value.password,
                        display_name: newUser.value.display_name,
                        role: newUser.value.role
                    })
                });

                if (!response.ok) {
                    if (response.status === 401) {
                        logout();
                        return;
                    }
                    const errorData = await response.json();
                    throw new Error(errorData.error || 'Failed to create user');
                }

                const data = await response.json();

                newUser.value = {
                    username: '',
                    password: '',
                    display_name: '',
                    role: 'user'
                };

                await loadUsers();
            } catch (err) {
                adminError.value = err.message;
            } finally {
                adminLoading.value = false;
            }
        };

        const toggleAdminPanel = () => {
            showAdminPanel.value = !showAdminPanel.value;
            if (showAdminPanel.value) {
                loadUsers().then(r => null);
            }
        };

        const entryNew = () => {
            addVisible.value = !addVisible.value;
        }

        const showEntries = () => {
            listVisible.value = !listVisible.value;
            localStorage.setItem('entriesList', listVisible.value ? 'true' : 'false');
        }

        // FCM токен пользователя
        const fcmToken = ref(null);

        // Получение FCM токена
        const getFCMToken = async () => {
            try {
                if (!window.firebaseMessaging || !window.firebaseGetToken) {
                    console.log('Firebase Messaging не инициализирован');
                    return null;
                }

                // Запросить разрешение на уведомления
                const permission = await Notification.requestPermission();
                if (permission !== 'granted') {
                    console.log('Разрешение на уведомления не предоставлено');
                    return null;
                }

                // Получить токен
                const token = await window.firebaseGetToken('YOUR_VAPID_KEY'); // Замените на ваш VAPID ключ из Firebase Console

                if (token) {
                    fcmToken.value = token;
                    console.log('FCM Token получен:', token);
                    return token;
                } else {
                    console.log('Не удалось получить FCM токен');
                    return null;
                }
            } catch (err) {
                console.error('Ошибка при получении FCM токена:', err);
                return null;
            }
        };

        // Сохранение FCM токена на сервере
        const saveFCMToken = async (token) => {
            if (!token || !isAuthenticated.value) return;

            try {
                const response = await fetch(API_URL, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Authorization': `Bearer ${getCookie('urine_tracker_auth')}`
                    },
                    body: JSON.stringify({
                        action: 'save_fcm_token',
                        fcm_token: token
                    })
                });

                if (response.ok) {
                    console.log('FCM токен сохранен на сервере');
                } else {
                    console.error('Ошибка при сохранении FCM токена');
                }
            } catch (err) {
                console.error('Ошибка при сохранении FCM токена:', err);
            }
        };

        // Получение последней записи
        const getLastEntry = () => {
            if (!entries.value || entries.value.length === 0) {
                return null;
            }

            // Найти последнюю запись по дате и времени среди всех записей
            let lastEntry = null;
            let lastTimestamp = null;

            for (const dateGroup of entries.value) {
                if (!dateGroup.entries || dateGroup.entries.length === 0) continue;

                for (const entry of dateGroup.entries) {
                    // Нормализовать дату
                    const normalizedDate = normalizeDate(dateGroup.date);
                    const dateParts = normalizedDate.split('-');
                    const year = parseInt(dateParts[0]);
                    const month = parseInt(dateParts[1]) - 1;
                    const day = parseInt(dateParts[2]);

                    // Получить время
                    const timeParts = entry.time ? entry.time.split(':').map(Number) : [0, 0];
                    const hours = timeParts[0] || 0;
                    const minutes = timeParts[1] || 0;

                    // Создать timestamp для сравнения
                    const entryTimestamp = new Date(year, month, day, hours, minutes).getTime();

                    if (!lastEntry || entryTimestamp > lastTimestamp) {
                        lastEntry = entry;
                        lastTimestamp = entryTimestamp;
                    }
                }
            }

            return lastEntry;
        };

        // Вычисление интервала уведомлений на основе последней записи
        const calculateNotificationInterval = () => {
            const lastEntry = getLastEntry();
            
            if (!lastEntry || !lastEntry.count) {
                // Если нет записей, использовать интервал по умолчанию (4 часа)
                return 4 * 60 * 60 * 1000; // 4 часа в миллисекундах
            }

            // Вычислить интервал: (amount / 2.5) минут, но не более 4 часов
            const minutes = lastEntry.count / 2.5;
            const maxMinutes = 4 * 60; // 4 часа = 240 минут
            const finalMinutes = Math.min(minutes, maxMinutes);
            
            // Преобразовать в миллисекунды
            return finalMinutes * 60 * 1000;
        };

        // Запуск FCM уведомлений
        const startNotifications = async () => {
            if (!isAuthenticated.value) return;

            try {
                // Получить FCM токен
                const token = await getFCMToken();
                if (token) {
                    // Сохранить токен на сервере
                    await saveFCMToken(token);
                    
                    // Вычислить интервал на основе последней записи
                    const intervalMs = calculateNotificationInterval();
                    const intervalMinutes = (intervalMs / 1000 / 60).toFixed(1);
                    console.log(`Интервал уведомлений: ${intervalMinutes} минут`);
                    
                    // Сохранить интервал на сервере для планирования уведомлений
                    await updateNotificationSchedule(intervalMs);
                } else {
                    console.log('Не удалось получить FCM токен');
                }
            } catch (err) {
                console.error('Ошибка при настройке FCM уведомлений:', err);
            }
        };

        // Обновление расписания уведомлений на сервере
        const updateNotificationSchedule = async (intervalMs) => {
            if (!isAuthenticated.value) return;

            try {
                const response = await fetch(API_URL, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Authorization': `Bearer ${getCookie('urine_tracker_auth')}`
                    },
                    body: JSON.stringify({
                        action: 'update_notification_schedule',
                        interval_ms: intervalMs
                    })
                });

                if (response.ok) {
                    console.log('Расписание уведомлений обновлено');
                } else {
                    console.error('Ошибка при обновлении расписания');
                }
            } catch (err) {
                console.error('Ошибка при обновлении расписания:', err);
            }
        };

        // Остановка уведомлений
        const stopNotifications = async () => {
            if (notificationInterval.value) {
                clearInterval(notificationInterval.value);
                notificationInterval.value = null;
            }
            
            // Удалить токен с сервера
            if (fcmToken.value && isAuthenticated.value) {
                try {
                    await fetch(API_URL, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Authorization': `Bearer ${getCookie('urine_tracker_auth')}`
                        },
                        body: JSON.stringify({
                            action: 'remove_fcm_token'
                        })
                    });
                } catch (err) {
                    console.error('Ошибка при удалении FCM токена:', err);
                }
            }
        };

        watch(entries, (newEntries) => {
            collapsedGroups.value = newEntries.map(() => false);
        });

        onMounted(async () => {
            await checkAuth();

            listVisible.value = (localStorage.getItem('entriesList') === 'true');
        });

        return {
            auth,
            isAuthenticated,
            isAdmin,
            showRegister,
            login,
            register,
            logout,
            entries,
            newEntry,
            loading,
            error,
            sort,
            clearTotal,
            selected,
            selectedItems,
            totalShown,
            entryCount,
            darkTheme,
            entryNew,
            showEntries,
            hidden,
            visibleEntries,
            collapsedGroups,
            addVisible,
            listVisible,
            addEntry,
            deleteEntry,
            changeSort,
            select,
            calculated,
            showAll,
            toggleTheme,
            toggleView,
            arrowClass,
            toggleDaySort,
            getDaySortIcon,
            getDaySortTitle,
            showAdminPanel,
            users,
            newUser,
            adminError,
            adminLoading,
            loadUsers,
            createUser,
            toggleAdminPanel,
            formatDate: (dateString) => {
                let completeDate = dateString;
                if (dateString.match(/^\d{2}-\d{2}$/)) {
                    const year = new Date().getFullYear();
                    completeDate = `${year}-${dateString}`;
                }

                try {
                    const parts = completeDate.split('-');
                    const date = new Date(parts[0], parts[1] - 1, parts[2]);
                    return date.toLocaleDateString(undefined, {
                        month: 'short',
                        day: 'numeric'
                    });
                } catch (e) {
                    console.error('Error formatting date:', dateString, e);
                    return dateString;
                }
            },
            selectedTotal: computed(() => {
                if (!selected.value.length) return null;
                selectedTotal = entries.value
                    .filter(group => selected.value.includes(group.date))
                    .reduce((sum, group) => sum + group.total, 0);
                return selectedTotal;
            }),
            allTotal: computed(() => entries.value.reduce((sum, group) => sum + group.total, 0)),
            colors: computed(() => {
                if (darkTheme.value) {
                    return {
                        '--color-main': 'red',
                    }
                } else {
                    return {
                        '--color-main': 'green'
                    }
                }
            }),
        };
    }
}).mount('#app');