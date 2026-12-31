document.addEventListener('DOMContentLoaded', () => {
  const searchInput = document.querySelector('.search input[type="search"]');
  const searchButton = document.querySelector('.search .btn');
  const joinButton = document.querySelector('.content .cn');
  const loginButton = document.querySelector('.form .btnn');
  const emailInput = document.querySelector('.form input[type="email"]');
  const passwordInput = document.querySelector('.form input[type="password"]');

  if (searchButton && searchInput) {
    searchButton.addEventListener('click', (event) => {
      event.preventDefault();
      const query = searchInput.value.trim();

      if (!query) {
        searchInput.placeholder = 'Please type something...';
        return;
      }

      searchButton.textContent = 'Searching...';
      setTimeout(() => {
        searchButton.textContent = 'Search';
        alert(`You searched for: ${query}`);
      }, 400);
    });
  }

  if (joinButton) {
    joinButton.addEventListener('click', (event) => {
      event.preventDefault();
      joinButton.textContent = 'Joined!';
      alert('Welcome aboard! You are now part of our community.');
    });
  }

  if (loginButton && emailInput && passwordInput) {
    loginButton.addEventListener('click', (event) => {
      event.preventDefault();
      const email = emailInput.value.trim();
      const password = passwordInput.value.trim();

      if (!email || !password) {
        alert('Please enter your email and password before logging in.');
        return;
      }

      loginButton.textContent = 'Logging in...';
      setTimeout(() => {
        loginButton.textContent = 'Login';
        alert(`Welcome back, ${email}!`);
      }, 500);
    });
  }
});