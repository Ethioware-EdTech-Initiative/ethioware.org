// Backend API URL
const BACKEND_URL = location.origin + '/cognify';

// Google OAuth Client ID
const GOOGLE_CLIENT_ID = '615874094558-7vat1vkdihe0htgq9siljg7sgk4sjlnv.apps.googleusercontent.com';

let statusMessageEl = null;
let googleScriptLoaded = false;

// Initialize when DOM is ready
document.addEventListener('DOMContentLoaded', () => {
  if (new URLSearchParams(location.search).has('code')) return;
  
  // Get status message element
  statusMessageEl = document.getElementById('status-message');
  if (!statusMessageEl) {
    console.error('Cognify Auth: status-message element not found in HTML!');
    // Try to create it if it doesn't exist
    const authCard = document.querySelector('.auth-card');
    if (authCard) {
      statusMessageEl = document.createElement('div');
      statusMessageEl.id = 'status-message';
      authCard.appendChild(statusMessageEl);
    } else {
      console.error('Cognify Auth: Cannot find auth-card element!');
      return;
    }
  }
  
  // Wait for Google Identity Services script to load
  if (typeof google !== 'undefined' && google.accounts) {
    googleScriptLoaded = true;
    initializeGoogleSignIn();
  } else {
    // Wait for the script to load
    const checkGoogleScript = setInterval(() => {
      if (typeof google !== 'undefined' && google.accounts) {
        googleScriptLoaded = true;
        clearInterval(checkGoogleScript);
        initializeGoogleSignIn();
      }
    }, 100);
    
    // Timeout after 5 seconds
    setTimeout(() => {
      if (!googleScriptLoaded) {
        clearInterval(checkGoogleScript);
        console.error('Cognify Auth: Google Identity Services failed to load');
        showStatus('Error: Google Sign-In failed to load. Please refresh the page.', 'error');
      }
    }, 5000);
  }
});

function initializeGoogleSignIn() {
  const container = document.getElementById('google-signin-container');
  
  if (!container) {
    console.error('Cognify Auth: google-signin-container element not found!');
    showStatus('Error: Page elements not loaded properly. Please refresh.', 'error');
    return;
  }
  
  if (typeof google === 'undefined' || !google.accounts) {
    console.error('Cognify Auth: Google Identity Services not loaded!');
    showStatus('Error: Google Sign-In not available. Please refresh the page.', 'error');
    return;
  }
  
  try {
    google.accounts.id.initialize({
      client_id: GOOGLE_CLIENT_ID,
      callback: handleCredentialResponse,
      context: 'signin',
      ux_mode: 'popup',
    });
    
    // Render the default Google Sign-In button
    google.accounts.id.renderButton(
      container,
      {
        type: 'standard',
        theme: 'filled_blue',
        size: 'large',
        text: 'signin_with',
        width: '300'
      }
    );
    
    // Offer one-tap sign-in
    google.accounts.id.prompt((notification) => {
      if (notification.isNotDisplayed() || notification.isSkippedMoment()) {
        console.log('Cognify Auth: One-tap not displayed');
      }
    });
  } catch (error) {
    console.error('Cognify Auth: Error rendering Google Sign-In button:', error);
    showStatus('Error initializing Google Sign-In. Please refresh the page.', 'error');
  }
}

async function handleCredentialResponse(response) {
  showStatus('Authenticating…', 'info');
  const params = new URLSearchParams(location.search);
  const extension = params.get('source') === 'extension';
  const state = params.get('state') || '';
  const codeChallenge = params.get('code_challenge') || '';
  // The extension retains the verifier. This page only receives the S256 challenge.
  if (extension && (!/^[A-Za-z0-9_-]{32,128}$/.test(state) || !/^[A-Za-z0-9_-]{43}$/.test(codeChallenge))) {
    showStatus('Please update the Cognify extension and restart sign-in from it.', 'error'); return;
  }
  try {
    const result = await Ethioware.request(BACKEND_URL + '/api/v1/auth/exchange', {
      method: 'POST', headers: {'Content-Type':'application/json'},
      body: JSON.stringify({googleToken:response.credential, mode:extension?'extension_code':'web_session', state, codeChallenge, codeChallengeMethod:'S256'})
    });
    if (extension) {
      if (!/^[A-Za-z0-9_-]{32,256}$/.test(result.authorizationCode || '') || result.state !== state) throw new Error('invalid_exchange');
      const redirect = new URL(location.origin + location.pathname);
      redirect.searchParams.set('code',result.authorizationCode); redirect.searchParams.set('state',state);
      redirect.searchParams.set('success','true'); location.replace(redirect.href);
    } else {
      // Backend must set its secure HttpOnly cookie; never accept a JWT for browser storage.
      if (result.sessionEstablished !== true) throw new Error('invalid_exchange');
      showStatus('You are signed in. You may close this tab.', 'success');
    }
  } catch (_) {
    showStatus('Sign-in is temporarily unavailable. Please try again or contact info@ethioware.org.', 'error');
  }
}
function showStatus(message, type = 'info') {
  const node = document.getElementById('status-message');
  if (!node) return;
  node.textContent = message; node.className = 'status status-' + type; node.style.display = 'block'; node.setAttribute('role','status');
}
