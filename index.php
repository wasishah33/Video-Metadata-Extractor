<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Video Metadata Extractor</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body>
    <div class="container mt-5">
        <h2 class="mb-4">Video Metadata Extractor</h2>
        <div class="card mb-4">
            <div class="card-body">
                <form id="videoForm" enctype="multipart/form-data">
                    <div class="mb-3">
                        <label for="videoFiles" class="form-label">Select video files</label>
                        <input class="form-control" type="file" id="videoFiles" name="file[]" multiple accept="video/*">
                    </div>
                    <button type="submit" class="btn btn-primary">Upload & Extract Metadata</button>
                </form>
            </div>
        </div>
        <div id="results" class="d-none">
            <h3>Results</h3>
            <div class="table-responsive">
                <table class="table table-striped table-bordered">
                    <thead>
                        <tr>
                            <th>File Name</th>
                            <th>MD5</th>
                            <th>Size</th>
                            <th>Frame</th>
                            <th>Frames</th>
                            <th>FPS</th>
                            <th>Codec</th>
                            <th>Duration</th>
                            <th>Format</th>
                            <th>Created Date</th>
                            <th>Modified Date</th>
                            <th>Screenshot</th>
                        </tr>
                    </thead>
                    <tbody id="resultsBody">
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
    document.getElementById('videoForm').addEventListener('submit', function(e) {
        e.preventDefault();
        const files = document.getElementById('videoFiles').files;
        if (!files.length) return;
        const results = [];
        let processed = 0;
        const tbody = document.getElementById('resultsBody');
        tbody.innerHTML = '';
        document.getElementById('results').classList.add('d-none');
        for (let i = 0; i < files.length; i++) {
            const formData = new FormData();
            formData.append('file', files[i]);
            fetch('process.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                results.push(data);
                processed++;
                if (processed === files.length) {
                    results.forEach(item => {
                        const row = document.createElement('tr');
                        row.innerHTML = `
                            <td>${item.fileName || ''}</td>
                            <td>${item.md5 || ''}</td>
                            <td>${item.size || ''}</td>
                            <td>${item.frame || ''}</td>
                            <td>${item.numFrames || ''}</td>
                            <td>${item.fps || ''}</td>
                            <td>${item.codec || ''}</td>
                            <td>${item.duration || ''}</td>
                            <td>${item.format || ''}</td>
                            <td>${item.createdDate || ''}</td>
                            <td>${item.modifiedDate || ''}</td>
                            <td>${item.screenshot ? `<img src='${item.screenshot}' style='width:120px;max-width:100%;' />` : ''}</td>
                        `;
                        tbody.appendChild(row);
                    });
                    document.getElementById('results').classList.remove('d-none');
                }
            })
            .catch(err => {
                processed++;
                alert('Error processing file: ' + files[i].name);
            });
        }
    });
    </script>
</body>
</html> 