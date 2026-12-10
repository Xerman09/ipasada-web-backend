<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>iPasada payment</title>
    <style>body{font-family:system-ui,sans-serif;display:flex;min-height:100vh;align-items:center;justify-content:center;margin:0;background:#fafaf7;color:#1c1917;text-align:center}main{max-width:22rem;padding:2rem}h1{font-size:1.25rem}p{color:#57534e}</style>
</head>
<body>
<main>
    @if ($linked)
        <h1>Account linked</h1>
        <p>Go back to the iPasada app. Your GCash or Maya rides are now paid from it when a driver accepts.</p>
    @elseif ($done)
        <h1>Payment sent</h1>
        <p>You can go back to the iPasada app. It updates as soon as GCash or Maya confirms.</p>
    @else
        <h1>Payment not completed</h1>
        <p>Nothing was charged. Go back to the iPasada app to try again or pay in cash.</p>
    @endif
</main>
</body>
</html>
