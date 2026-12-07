import { TestBed } from '@angular/core/testing';
import { ActivatedRoute, convertToParamMap, provideRouter, Router } from '@angular/router';
import { of, Subject, throwError } from 'rxjs';
import { ApiResponse, AreaAvailabilitySummary, LeaveRequest } from '../../../../core/models';
import { HrRequestService } from '../../../../core/services/hr-services';
import { DocumentService } from '../../../../core/services/document.service';
import { HrRequestDetailComponent } from './hr-request-detail.component';

const request: LeaveRequest = {
  id: 7, employee_id: 1, start_date: '2026-09-29', end_date: '2026-10-02',
  reason: 'Permiso', request_date: '2026-09-20', status: 'PENDING',
  category: { id: 1, name: 'Permiso', requires_document: false, minimum_advance_days: 0, active: true },
};
const summary: AreaAvailabilitySummary = {
  blocked_dates: ['2026-09-30'], is_exempt: false,
  dates: [
    { date: '2026-09-29', approved_count: 1, limit: 2, available: true },
    { date: '2026-09-30', approved_count: 2, limit: 2, available: false },
  ],
};
const response = <T>(data: T): ApiResponse<T> => ({ success: true, message: 'OK', data });

describe('Detalle RRHH: disponibilidad informativa', () => {
  const service = { getById: vi.fn(), getAvailability: vi.fn(), approve: vi.fn(), reject: vi.fn(), deleteRequest: vi.fn() };

  beforeEach(() => {
    vi.resetAllMocks();
    service.getById.mockReturnValue(of(response(request)));
    service.getAvailability.mockReturnValue(of(response(summary)));
    TestBed.configureTestingModule({
      imports: [HrRequestDetailComponent],
      providers: [
        provideRouter([]),
        { provide: ActivatedRoute, useValue: { snapshot: { paramMap: convertToParamMap({ id: '7' }) } } },
        { provide: HrRequestService, useValue: service },
        { provide: DocumentService, useValue: {} },
      ],
    });
  });

  function render() {
    const fixture = TestBed.createComponent(HrRequestDetailComponent);
    fixture.detectChanges();
    return fixture;
  }

  it.each(['approve', 'reject'] as const)('permite adjuntar al %s, conserva el archivo ante un error y evita doble envío', action => {
    const fixture = render();
    const component = fixture.componentInstance;
    const file = new File(['datos'], 'respuesta.pdf', { type: 'application/pdf' });
    const input = fixture.nativeElement.querySelector('.response-attachment input') as HTMLInputElement;
    Object.defineProperty(input, 'files', { value: [file], configurable: true });
    input.dispatchEvent(new Event('change'));
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.response-filename').textContent).toContain(file.name);
    const pending = new Subject<ApiResponse<LeaveRequest>>();
    service[action].mockReturnValue(pending);
    const submit = () => action === 'approve' ? component.doApprove('Respuesta') : component.doReject('Respuesta');
    submit(); submit();
    expect(service[action]).toHaveBeenCalledTimes(1);
    expect(service[action]).toHaveBeenCalledWith(7, action === 'approve' ? 'Respuesta' : { observation: 'Respuesta' }, file);
    component.removeResponseFile();
    expect(component.responseFile()).toBe(file);
    pending.error({ error: { errors: { response_document: ['No se pudo guardar el adjunto'] } } });
    expect(component.approvalError()).toContain('No se pudo guardar el adjunto');
    expect(component.responseFile()).toBe(file);
    component.removeResponseFile();
    expect(component.responseFile()).toBeNull();
  });

  it('rechaza formatos o tamaños inválidos y permite quitar la selección', () => {
    const fixture = render();
    const component = fixture.componentInstance;
    const input = fixture.nativeElement.querySelector('.response-attachment input') as HTMLInputElement;
    for (const file of [new File(['datos'], 'script.exe'), new File([], 'vacio.pdf')]) {
      Object.defineProperty(input, 'files', { value: [file], configurable: true });
      input.dispatchEvent(new Event('change'));
      expect(component.responseFileError()).not.toBe('');
      component.doApprove('Comentario');
      expect(service.approve).not.toHaveBeenCalled();
      component.removeResponseFile();
      expect(component.responseFileError()).toBe('');
    }
  });

  it('identifica el documento de RRHH y oculta el selector tras responder', () => {
    service.getById.mockReturnValue(of(response({ ...request, status: 'REJECTED', documents: [
      { id: 8, source: 'HR', original_name: 'respuesta.pdf', download_url: '/api/hr/requests/7/documents/8' },
    ] })));
    const fixture = render();
    expect(fixture.nativeElement.textContent).toContain('Adjunto de RRHH: respuesta.pdf');
    expect(fixture.nativeElement.querySelector('.response-attachment')).toBeNull();
  });

  it('muestra cada comprobante y abre o descarga el documento elegido', () => {
    const documents = [1, 2, 3].map(id => ({ id, original_name: `sustento-${id}.pdf`, download_url: `/api/hr/requests/7/documents/${id}` }));
    service.getById.mockReturnValue(of(response({ ...request, documents })));
    const fixture = render();
    const open = vi.spyOn(fixture.componentInstance, 'openDocument').mockImplementation(() => {});
    const download = vi.spyOn(fixture.componentInstance, 'downloadDocument').mockImplementation(() => {});
    const buttons = fixture.nativeElement.querySelectorAll('.info-item .doc-link') as NodeListOf<HTMLButtonElement>;
    expect(buttons.length).toBe(6);
    for (const document of documents) expect(fixture.nativeElement.textContent).toContain(document.original_name);
    buttons[2].click();
    buttons[5].click();
    expect(open).toHaveBeenCalledWith(documents[1]);
    expect(download).toHaveBeenCalledWith(documents[2]);
  });

  it.each([
    ['2026-10-31T19:35:00.000000Z', '31/10/2026 14:35'],
    ['2026-11-01T02:10:00.000000Z', '31/10/2026 21:10'],
    ['2026-10-31T14:35:00-05:00', '31/10/2026 14:35'],
  ])('muestra la creación %s en hora de Lima', (timestamp, expected) => {
    service.getById.mockReturnValue(of(response({ ...request, request_date: timestamp })));
    const fixture = render();
    expect(fixture.nativeElement.querySelector('.creation-date').textContent).toContain(expected);
    expect(fixture.nativeElement.querySelector('.creation-date').textContent).toContain('(Lima)');
    expect(fixture.componentInstance.request()?.start_date).toBe(request.start_date);
    expect(fixture.componentInstance.request()?.end_date).toBe(request.end_date);
  });

  it.each(['', 'Coordinar entrega de pendientes.'])('aprueba con comentario opcional (%s) y lo muestra al recibir la respuesta', async comment => {
    const result = new Subject<ApiResponse<LeaveRequest>>();
    service.approve.mockReturnValue(result);
    const fixture = render();
    fixture.nativeElement.querySelector('.btn-approve').click();
    fixture.detectChanges();
    await fixture.whenStable();
    const textarea = fixture.nativeElement.querySelector('textarea') as HTMLTextAreaElement;
    expect(textarea.maxLength).toBe(2000);
    textarea.value = comment;
    textarea.dispatchEvent(new Event('input'));
    fixture.detectChanges();
    const button = fixture.nativeElement.querySelector('.modal-footer .btn-success') as HTMLButtonElement;
    expect(button.disabled).toBe(false);
    button.click();
    fixture.detectChanges();
    expect(service.approve).toHaveBeenCalledWith(7, comment);
    fixture.componentInstance.doApprove(comment);
    expect(service.approve).toHaveBeenCalledTimes(1);
    result.next(response({ ...request, status: 'APPROVED', rrhh_observation: comment }));
    result.complete();
    fixture.detectChanges();
    expect(fixture.componentInstance.processing()).toBe(false);
    if (comment) {
      expect(fixture.nativeElement.textContent).toContain('Comentario de aprobación:');
      expect(fixture.nativeElement.textContent).toContain(comment);
    }
  });

  it('cancelar no aprueba y rechazar sigue exigiendo motivo', async () => {
    const fixture = render();
    fixture.nativeElement.querySelector('.btn-approve').click();
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.nativeElement.querySelector('.modal-footer .btn-secondary').click();
    fixture.detectChanges();
    expect(service.approve).not.toHaveBeenCalled();
    expect(fixture.nativeElement.querySelector('[role="dialog"]')).toBeNull();
    fixture.nativeElement.querySelector('.btn-reject').click();
    fixture.detectChanges();
    await fixture.whenStable();
    expect(fixture.nativeElement.querySelector('.modal-footer .btn-danger').disabled).toBe(true);
    expect(service.reject).not.toHaveBeenCalled();
  });

  it('rechaza comentarios demasiado largos y muestra errores de aprobación', () => {
    const fixture = render();
    fixture.componentInstance.doApprove('a'.repeat(2001));
    expect(service.approve).not.toHaveBeenCalled();
    service.approve.mockReturnValue(throwError(() => ({ error: { message: 'El área alcanzó el límite de permisos.' } })));
    fixture.componentInstance.doApprove('Aprobado');
    fixture.detectChanges();
    expect(fixture.componentInstance.request()?.status).toBe('PENDING');
    expect(fixture.nativeElement.textContent).toContain('El área alcanzó el límite de permisos.');
    expect(fixture.componentInstance.processing()).toBe(false);
  });

  it('carga al abrir, resalta fechas y no aprueba ni rechaza automáticamente', () => {
    const fixture = render();
    const element: HTMLElement = fixture.nativeElement;
    expect(service.getAvailability).toHaveBeenCalledWith(7, '2026-09-29', '2026-09-30');
    expect(element.querySelectorAll('.availability-day.requested')).toHaveLength(2);
    expect(element.querySelectorAll('.availability-day.near')).toHaveLength(1);
    expect(element.querySelectorAll('.availability-day.full')).toHaveLength(1);
    expect(element.textContent).toContain('Una o más fechas del periodo ya alcanzaron');
    const fullDay = element.querySelector<HTMLButtonElement>('.availability-day.full')!;
    fullDay.click();
    fixture.detectChanges();
    expect(fixture.componentInstance.selectedDate()).toBe('2026-09-30');
    expect(element.querySelector('.availability-note')?.textContent).toContain('2 / 2');
    expect(service.approve).not.toHaveBeenCalled();
    expect(service.reject).not.toHaveBeenCalled();
  });

  it('navega solo dentro de la solicitud y descarta respuestas del mes anterior', () => {
    const pending = new Subject<ApiResponse<AreaAvailabilitySummary>>();
    service.getAvailability.mockReturnValueOnce(pending);
    const fixture = render();
    const component = fixture.componentInstance;
    const october = { ...summary, blocked_dates: [], dates: [{ date: '2026-10-01', approved_count: 0, limit: 2, available: true }] };
    service.getAvailability.mockReturnValue(of(response(october)));
    component.changeAvailabilityMonth(1);
    pending.next(response(summary));
    expect(service.getAvailability).toHaveBeenLastCalledWith(7, '2026-10-01', '2026-10-02');
    expect(component.availability()).toEqual(october);
    expect(component.availabilityMessage()).toContain('No se detectan conflictos');
    component.changeAvailabilityMonth(1);
    expect(service.getAvailability).toHaveBeenCalledTimes(2);
  });

  it('una justificación muestra conteos neutrales y la exención, sin alertas de cupo', () => {
    service.getAvailability.mockReturnValue(of(response({ ...summary, is_exempt: true, blocked_dates: [] })));
    const fixture = render();
    const element: HTMLElement = fixture.nativeElement;
    expect(element.textContent).toContain('Las justificaciones de falta no están sujetas al límite');
    expect(element.textContent).not.toContain('Tope alcanzado');
    expect(element.querySelector('.availability-day.full, .availability-day.near')).toBeNull();
    expect(fixture.componentInstance.availabilityMessage()).toBe('');
  });

  it('un error no se interpreta como disponibilidad y permite reintentar', () => {
    service.getAvailability.mockReturnValueOnce(throwError(() => new Error('Sin conexión')));
    const fixture = render();
    const element: HTMLElement = fixture.nativeElement;
    expect(element.querySelector('[role="alert"]')?.textContent).toContain('No se pudo consultar');
    expect(element.textContent).not.toContain('No se detectan conflictos');
    element.querySelector<HTMLButtonElement>('.availability-section .doc-link')!.click();
    fixture.detectChanges();
    expect(element.querySelector('[role="alert"]')).toBeNull();
    expect(service.getAvailability).toHaveBeenCalledTimes(2);
  });

  it('no carga el bloque para solicitudes ya resueltas y reconoce sin límite', () => {
    service.getById.mockReturnValue(of(response({ ...request, status: 'APPROVED' })));
    const fixture = render();
    expect(service.getAvailability).not.toHaveBeenCalled();
    expect(fixture.nativeElement.querySelector('.availability-section')).toBeNull();
    const day = { date: '2026-09-29', approved_count: 20, limit: null, available: true };
    expect(fixture.componentInstance.availabilityStatus(day)).toBe('Disponible');
    expect(fixture.componentInstance.dayDescription(day)).toContain('20 / sin límite');
  });

  it('eliminar requiere confirmación y vuelve a la lista solo después de éxito', () => {
    const fixture = render();
    const element: HTMLElement = fixture.nativeElement;
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    service.deleteRequest.mockReturnValue(of(response(null)));
    Array.from(element.querySelectorAll('button')).find(button => button.textContent?.includes('Eliminar solicitud'))!.click();
    fixture.detectChanges();
    expect(service.deleteRequest).not.toHaveBeenCalled();
    expect(element.querySelector('[role="dialog"]')?.textContent).toContain('Esta acción no se puede deshacer');
    Array.from(element.querySelectorAll('[role="dialog"] button')).find(button => button.textContent?.includes('Eliminar definitivamente'))!.dispatchEvent(new MouseEvent('click'));
    expect(service.deleteRequest).toHaveBeenCalledWith(7);
    expect(navigate).toHaveBeenCalledWith(['/hr/requests']);
  });

  it('un fallo al eliminar mantiene el detalle visible y muestra el error', () => {
    const fixture = render();
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    service.deleteRequest.mockReturnValue(throwError(() => ({ error: { message: 'No se pudo eliminar.' } })));
    fixture.componentInstance.deleteRequest();
    fixture.detectChanges();
    expect(fixture.nativeElement.textContent).toContain('No se pudo eliminar.');
    expect(navigate).not.toHaveBeenCalled();
    expect(fixture.componentInstance.processing()).toBe(false);
  });
});
