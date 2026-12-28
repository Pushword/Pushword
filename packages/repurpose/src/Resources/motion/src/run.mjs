import {execFileSync, spawn, spawnSync} from 'node:child_process';
import {renameSync, watch} from 'node:fs';
import {copyFile} from 'node:fs/promises';
import {resolve} from 'node:path';
import {fileURLToPath} from 'node:url';
import {build} from './build.mjs';

const [command, ...options] = process.argv.slice(2);
if (!['studio', 'render', 'still'].includes(command)) throw new Error('Expected studio, render or still.');
const video = await build();
let frame = 0;
let args;
if (command === 'still') {
  frame = Number((options[0] ?? '--frame=0').replace(/^--frame=/, ''));
  if (options.length > 1 || !Number.isSafeInteger(frame) || frame < 0 || frame >= video.durationInFrames) {
    throw new Error(`--frame must be an integer from 0 to ${video.durationInFrames - 1}.`);
  }
  args = ['snapshot', '--at', String(frame / video.fps), '--no-end', '--keep', '--output', 'out/stills', '--json'];
} else if (command === 'studio') {
  args = ['preview', '--no-open', '--foreground', ...options];
} else {
  args = ['render', '--output', 'out/video.mp4', '--workers', '2', ...options];
}

// HyperFrames signs its renders: copy the streams into a file that carries no tag.
function stripMetadata(file) {
  const codec = execFileSync('ffprobe', ['-v', 'error', '-select_streams', 'v:0', '-show_entries', 'stream=codec_name', '-of', 'csv=p=0', file], {encoding: 'utf8'}).trim();
  const clean = file.replace(/(\.\w+)$/, '.clean$1');
  const isWebm = /\.webm$/i.test(file);
  // Picture and sound only: a MOV or MP4 also stores its chapters as a text track.
  execFileSync('ffmpeg', ['-v', 'error', '-y', '-i', file, '-map', '0:v', '-map', '0:a?', '-c', 'copy',
    // A WebM declares its transparency in a tag of its video stream.
    '-map_metadata', '-1', ...(isWebm ? ['-map_metadata:s:v', '0:s:v'] : ['-map_metadata:s', '-1']),
    '-map_chapters', '-1', '-fflags', '+bitexact', '-metadata:s', 'encoder=',
    // x264 also writes its settings into the stream itself, as an SEI unit.
    ...(codec === 'h264' ? ['-bsf:v', 'filter_units=remove_types=6'] : []),
    ...(isWebm ? [] : ['-movflags', '+faststart']), clean], {stdio: ['ignore', 'ignore', 'inherit']});
  renameSync(clean, file);
}

// The last output option wins, as the renderer is given the default one first.
function outputFile(options) {
  let output = 'out/video.mp4';
  for (const [index, option] of options.entries()) {
    if (['-o', '--output'].includes(option)) output = options[index + 1];
    else output = /^--output=(.+)/.exec(option)?.[1] ?? output;
  }
  return output;
}

const cli = fileURLToPath(new URL('bin/hyperframes.mjs', import.meta.resolve('hyperframes/package.json')));
const settings = {
  cwd: fileURLToPath(new URL('../', import.meta.url)),
  env: {...process.env, HYPERFRAMES_NO_TELEMETRY: '1'},
};
if (command === 'studio') {
  let timer;
  const rebuild = () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
      // A fresh process reloads authored modules instead of Node's import cache.
      const result = spawnSync(process.execPath, ['src/build.mjs'], {...settings, stdio: 'inherit'});
      if (result.error) console.error(result.error);
    }, 100);
  };
  const watchers = ['../timeline.json', './'].map((path) => watch(new URL(path, import.meta.url), rebuild));
  const child = spawn(process.execPath, [cli, ...args], {...settings, stdio: 'inherit'});
  child.on('error', (error) => { throw error; });
  child.on('exit', (code) => {
    clearTimeout(timer);
    for (const watcher of watchers) watcher.close();
    process.exitCode = code ?? 1;
  });
} else {
  const result = spawnSync(process.execPath, [cli, ...args], {
    ...settings, stdio: command === 'still' ? ['ignore', 'pipe', 'inherit'] : 'inherit', encoding: 'utf8',
  });
  if (result.error) throw result.error;
  if (result.status !== 0) process.exit(result.status ?? 1);
  if (command === 'still') {
    const snapshot = JSON.parse(result.stdout);
    await copyFile(snapshot.frames[0].path, new URL('../out/preview.png', import.meta.url));
    console.log(JSON.stringify({result: 'done', frame, file: 'out/preview.png'}));
  } else {
    const output = outputFile(options);
    if (/\.(mp4|mov|webm)$/i.test(output)) stripMetadata(resolve(settings.cwd, output));
  }
}
