@include('errors.layout', [
    'code' => '429',
    'title' => 'Request throttled',
    'classification' => 'AUTHENTICATION RATE LIMIT',
    'message' => 'AUTHENTICATION LIMIT REACHED // Retry in '.$retryAfter.' seconds.',
    'networkStatus' => 'RETRY IN '.$retryAfter.' SECONDS',
])
