import { TestBed } from '@angular/core/testing';
import { provideHttpClient, withInterceptors } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { provideRouter } from '@angular/router';
import { firstValueFrom } from 'rxjs';
import { HrRequestService } from './hr-services';
import { StorageService } from './storage.service';
import { authInterceptor } from '../interceptors/auth.interceptor';
import { environment } from '../../../environments/environment';

describe('Respuesta RRHH: adjunto opcional', () => {
  let service: HrRequestService;
  let http: HttpTestingController;
  const response = { success: true, message: 'OK', data: {
    id: 7, status: 'APROBADA', start_date: '2026-12-10', end_date: '2026-12-10',
    category: { id: 1, name: 'Permiso', active: true },
    documents: [{ id: 8, source: 'HR', original_name: 'respuesta.pdf', download_url: '/api/hr/requests/7/documents/8' }],
  } };
  beforeEach(() => {
    TestBed.configureTestingModule({ providers: [provideHttpClient(withInterceptors([authInterceptor])), provideHttpClientTesting(), provideRouter([]),
      { provide: StorageService, useValue: { getToken: () => 'token-hr', clear: vi.fn() } },
    ] });
    service = TestBed.inject(HrRequestService);
    http = TestBed.inject(HttpTestingController);
  });
  afterEach(() => { http.verify(); vi.restoreAllMocks(); });

  it.each(['approve', 'reject'] as const)('mantiene JSON para %s sin adjunto', action => {
    (action === 'approve' ? service.approve(7, 'Comentario') : service.reject(7, { observation: 'Comentario' })).subscribe();
    const req = http.expectOne(`${environment.apiUrl}/hr/requests/7/${action}`);
    expect(req.request.body).toEqual({ observation: 'Comentario' });
    req.flush(response);
  });

  it.each(['approve', 'reject'] as const)('envía %s con comentario, nombre, bytes, Bearer y bypass del SW', async action => {
    const file = new File([new Uint8Array([1, 2, 3, 4])], 'respuesta.pdf', { type: 'application/pdf' });
    const result = firstValueFrom(action === 'approve' ? service.approve(7, 'Comentario', file) : service.reject(7, { observation: 'Comentario' }, file));
    const req = await vi.waitFor(() => http.expectOne(r => r.url.endsWith(`/7/${action}`)));
    expect(req.request.params.get('ngsw-bypass')).toBe('true');
    expect(req.request.params.get('with_document')).toBe('1');
    expect(req.request.headers.get('Authorization')).toBe('Bearer token-hr');
    expect(req.request.headers.has('Content-Type')).toBe(false);
    const form = req.request.body as FormData;
    expect(form.get('observation')).toBe('Comentario');
    const uploaded = form.get('response_document') as File;
    expect(uploaded).not.toBe(file);
    expect(uploaded.name).toBe(file.name);
    const bytes = await new Promise<ArrayBuffer>(resolve => {
      const reader = new FileReader();
      reader.onload = () => resolve(reader.result as ArrayBuffer);
      reader.readAsArrayBuffer(uploaded);
    });
    expect(Array.from(new Uint8Array(bytes))).toEqual([1, 2, 3, 4]);
    req.flush(response);
    expect((await result).data.documents?.[0].source).toBe('HR');
  });

  it('no responde si falla la lectura del adjunto', async () => {
    vi.spyOn(FileReader.prototype, 'readAsArrayBuffer').mockImplementation(() => { throw new Error('Lectura fallida'); });
    await expect(firstValueFrom(service.approve(7, '', new File(['datos'], 'foto.heic')))).rejects.toThrow('No se pudo leer');
    http.expectNone(req => req.url.includes('/approve'));
  });

  it.each([0, 10 * 1024 * 1024 + 1])('rechaza el archivo de %s bytes sin enviar HTTP', async size => {
    const file = new File(['datos'], 'respuesta.pdf');
    Object.defineProperty(file, 'size', { value: size });
    await expect(firstValueFrom(service.approve(7, '', file))).rejects.toThrow();
    http.expectNone(req => req.url.includes('/approve'));
  });
});
